<?php

declare(strict_types=1);

use App\Module\Background\DTO\OutboxClaim;
use App\Module\Background\Repository\Outbox;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Process\Process;

it('rolls back the business write and its outbox intent together', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $outbox = new Outbox($db);
    $key = bin2hex(random_bytes(16));

    expect(fn () => $outbox->append($key, 'probe.accepted', 1, 'c2e09291-3906-41d9-aeef-817353074a80'))
        ->toThrow(LogicException::class, 'business transaction');
    expect(fn () => $db->transactional(function (Connection $db) use ($key, $outbox): void {
        $db->executeStatement("INSERT INTO public.sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES (?, '', 1, 1)", [$key]);
        $outbox->append($key, 'probe.accepted', 1, 'c2e09291-3906-41d9-aeef-817353074a80');
        expect($db->fetchOne('SELECT count(*) FROM public.background_outbox WHERE intent_key = ?', [$key]))->toBe(1);

        throw new RuntimeException('Reject the probe business write.');
    }))->toThrow(RuntimeException::class, 'Reject the probe business write.');

    expect($db->fetchOne('SELECT count(*) FROM public.sessions WHERE sess_id = ?', [$key]))->toBe(0);
    expect($db->fetchOne('SELECT count(*) FROM public.background_outbox WHERE intent_key = ?', [$key]))->toBe(0);
});

it('recovers a committed intent after the producer dies without publishing', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $key = bin2hex(random_bytes(16));
    $producer = new Process([PHP_BINARY, 'tests/Support/outbox-probe.php', 'commit', $key], dirname(__DIR__, 2), timeout: 10);
    $producer->start();

    try {
        expect($producer->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, "committed\n")))->toBeTrue();
        $producer->signal(SIGKILL);
        $producer->wait();
        expect($producer->getTermSignal())->toBe(SIGKILL);

        expect($db->fetchOne('SELECT count(*) FROM public.sessions WHERE sess_id = ?', [$key]))->toBe(1);
        $claim = (new Outbox($db))->claim('relay-restart', 1, 30)[0] ?? null;
        expect($claim?->id)->toBe($db->fetchOne('SELECT id FROM public.background_outbox WHERE intent_key = ?', [$key]));
        expect($claim?->messageType)->toBe('probe.accepted');
        expect($claim?->schemaVersion)->toBe(1);
        expect($claim?->referenceId)->toBe('c2e09291-3906-41d9-aeef-817353074a80');
        expect($claim?->fencingToken)->toBe(1);
        expect($db->fetchOne('SELECT published_at FROM public.background_outbox WHERE intent_key = ?', [$key]))->toBeNull();
    } finally {
        $producer->stop(0);
        $db->executeStatement('DELETE FROM public.background_outbox WHERE intent_key = ?', [$key]);
        $db->executeStatement('DELETE FROM public.sessions WHERE sess_id = ?', [$key]);
    }
});

it('lets independent relays skip a locked row, claim bounded batches and recover expired leases', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $lock = DriverManager::getConnection($db->getParams());
    $outbox = new Outbox($db);
    $prefix = bin2hex(random_bytes(16));
    $otherRelay = new Process([PHP_BINARY, 'tests/Support/outbox-probe.php', 'claim', 'relay-other'], dirname(__DIR__, 2), timeout: 5);

    try {
        $ids = $db->transactional(function () use ($outbox, $prefix): array {
            $ids = [];
            foreach (['-4 hours', '-3 hours', '-2 hours', '-1 hour', '+1 hour'] as $index => $offset) {
                $ids[] = $outbox->append($prefix.':'.$index, 'probe.accepted', 1, 'c2e09291-3906-41d9-aeef-817353074a80', new DateTimeImmutable($offset));
            }

            return $ids;
        });
        $lock->beginTransaction();
        $lock->fetchOne('SELECT id FROM public.background_outbox WHERE id = ? FOR UPDATE', [$ids[0]]);

        $otherRelay->start();
        $ours = $outbox->claim('relay-local', 2, 30);
        expect($otherRelay->wait())->toBe(0);
        $theirs = json_decode($otherRelay->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        expect($ours)->toHaveCount(2);
        expect($theirs)->toHaveCount(1);
        expect([$ours[0]->id, $ours[1]->id, $theirs[0]])->toEqualCanonicalizing(array_slice($ids, 1, 3));
        expect($outbox->claim('relay-local', 10, 30))->toBe([]);
        $lock->commit();

        $previous = $ours[0];
        $db->executeStatement("UPDATE public.background_outbox SET lease_expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE id = ?", [$previous->id]);
        $recovered = $outbox->claim('relay-recovery', 10, 30);
        expect(array_map(static fn (OutboxClaim $claim): string => $claim->id, $recovered))->toEqualCanonicalizing([$ids[0], $previous->id]);
        foreach ($recovered as $claim) {
            expect($claim->fencingToken)->toBe($claim->id === $previous->id ? 2 : 1);
            expect($claim->leaseOwner)->toBe('relay-recovery');
        }
    } finally {
        $otherRelay->stop(0);
        if ($lock->isTransactionActive()) {
            $lock->rollBack();
        }
        $lock->close();
        $db->executeStatement('DELETE FROM public.background_outbox WHERE intent_key LIKE ?', [$prefix.':%']);
    }
});

it('rejects unbounded claims and claims inside a transaction it cannot commit', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $outbox = new Outbox($db);

    expect(fn () => $outbox->claim('relay-local', 101, 30))->toThrow(InvalidArgumentException::class);
    $db->transactional(function () use ($outbox): void {
        expect(fn () => $outbox->claim('relay-local', 1, 30))->toThrow(LogicException::class, 'outside a caller transaction');
    });
});
