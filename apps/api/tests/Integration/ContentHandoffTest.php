<?php

declare(strict_types=1);

use App\Module\Content\EventConditionsProvider;
use App\Module\Content\UnknownEvent;
use App\Tests\Support\ContentHandoffFixture;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect(ContentHandoffFixture::apply($db))->toBe('applied');
});

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement('DELETE FROM content_outbox');
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL WHERE id=1');
});

it('refuses to borrow or end a transaction opened by the consumer', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $provider = self::getContainer()->get(EventConditionsProvider::class);
    $db->beginTransaction();
    try {
        $called = false;
        expect(static function () use ($provider, &$called): void {
            $provider->withLocked(Fixture::EVENT, static function () use (&$called): void {
                $called = true;
            });
        })->toThrow(LogicException::class);
        expect($called)->toBeFalse()->and($db->getTransactionNestingLevel())->toBe(1);
    } finally {
        $db->rollBack();
    }
});

it('rejects unknown events in both consumer reads', function (): void {
    $provider = self::getContainer()->get(EventConditionsProvider::class);
    $unknown = '00000000-0000-4000-8000-000000000005';
    expect(fn () => $provider->known($unknown))->toThrow(UnknownEvent::class)
        ->and(fn () => $provider->withLocked($unknown, static fn () => throw new RuntimeException('Unexpected callback')))->toThrow(UnknownEvent::class);
});

it('reads the new generation on the same connection after actually waiting for sync', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $provider = self::getContainer()->get(EventConditionsProvider::class);
    $syncInput = new InputStream();
    $consumerInput = new InputStream();
    $sync = new Process([PHP_BINARY, 'tests/Support/content-handoff-probe.php', 'sync'], dirname(__DIR__, 2), input: $syncInput, timeout: 10);
    $consumer = new Process([PHP_BINARY, 'tests/Support/content-handoff-probe.php', 'consumer'], dirname(__DIR__, 2), input: $consumerInput, timeout: 10);

    $pid = static function (Process $worker): int {
        $worker->start();
        expect($worker->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, '"pid"')))->toBeTrue();

        return json_decode(explode("\n", $worker->getOutput())[0], true, flags: JSON_THROW_ON_ERROR)['pid'];
    };
    $waitForLock = static function (Process $worker, int $workerPid) use ($db): bool {
        $deadline = hrtime(true) + 750_000_000;
        do {
            if (!$worker->isRunning()) {
                return false;
            }
            if ((int) $db->fetchOne('SELECT count(*) FROM pg_locks WHERE pid=? AND NOT granted', [$workerPid]) > 0) {
                return true;
            }
            usleep(5000);
        } while (hrtime(true) < $deadline);

        return false;
    };

    try {
        $syncPid = $pid($sync);
        $consumerPid = $pid($consumer);
        // Sync must lock the first UUID before it can wait on the second.
        $db->beginTransaction();
        $db->fetchOne('SELECT id FROM content_document WHERE id=? FOR UPDATE', [ContentHandoffFixture::SECOND_EVENT]);
        $syncInput->write("apply\n");
        $syncInput->close();
        expect($waitForLock($sync, $syncPid))->toBeTrue();
        expect($provider->known(Fixture::EVENT)->priceMinor)->toBe(19900);

        $consumerInput->write("lock\n");
        $consumerInput->close();
        expect($waitForLock($consumer, $consumerPid))->toBeTrue();
        $db->commit();

        expect($sync->wait())->toBe(0)->and(trim(explode("\n", $sync->getOutput())[1]))->toBe('applied');
        expect($consumer->wait())->toBe(0)
            ->and(json_decode(explode("\n", $consumer->getOutput())[1], true, flags: JSON_THROW_ON_ERROR))->toBe([
                'transaction' => true,
                'isolation' => 'read committed',
                'generation' => 2,
                'priceMinor' => 29900,
                'status' => 'hidden',
                'capacity' => 1,
            ]);
    } finally {
        if ($db->isTransactionActive()) {
            $db->rollBack();
        }
        $syncInput->close();
        $consumerInput->close();
        $sync->stop();
        $consumer->stop();
    }
});
