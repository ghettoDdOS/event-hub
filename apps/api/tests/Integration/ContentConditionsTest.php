<?php

declare(strict_types=1);

use App\Module\Content\ContentSynchronizer;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\KnownConditions;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL WHERE id=1');
    $db->executeStatement('CREATE TABLE content_test_booking (event_id UUID NOT NULL, price_minor BIGINT NOT NULL)');
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot()), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
});

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement('DROP TABLE content_test_booking');
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL WHERE id=1');
});

it('rolls back the future write together with locked conditions on callback failure', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $provider = new EventConditionsProvider($db);
    expect(fn () => $provider->withLocked(Fixture::EVENT, static function (KnownConditions $conditions) use ($db): void {
        $db->executeStatement('INSERT INTO content_test_booking VALUES (?,?)', [$conditions->eventId, $conditions->priceMinor]);
        throw new RuntimeException('abort');
    }))->toThrow(RuntimeException::class, 'abort');
    expect((int) $db->fetchOne('SELECT count(*) FROM content_test_booking'))->toBe(0)->and($db->isTransactionActive())->toBeFalse();
});

it('orders a real competing write before hiding and preserves its accepted price', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $input = new Symfony\Component\Process\InputStream();
    $booking = new Process([PHP_BINARY, 'tests/Support/content-process.php', 'booking'], dirname(__DIR__, 2));
    $booking->setInput($input);
    $booking->setTimeout(15);
    $sync = new Process([PHP_BINARY, 'tests/Support/content-process.php', 'sync'], dirname(__DIR__, 2));
    $sync->setTimeout(15);
    try {
        $booking->start();
        expect($booking->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'locked')))->toBeTrue();
        $sync->start();
        expect($sync->waitUntil(static fn (string $type, string $output): bool => str_contains($output, '"pid"')))->toBeTrue();
        $pid = json_decode(explode("\n", $sync->getOutput())[0], true, 8, JSON_THROW_ON_ERROR)['pid'];
        $deadline = microtime(true) + 2;
        do {
            $waiting = (int) $db->fetchOne('SELECT count(*) FROM pg_locks WHERE pid=? AND NOT granted', [$pid]) > 0;
            if (!$waiting) {
                usleep(10000);
            }
        } while (!$waiting && microtime(true) < $deadline);
        expect($waiting)->toBeTrue()
            ->and((new EventConditionsProvider($db))->known(Fixture::EVENT)->status)->toBe('published');
        $input->write("commit\n");
        $input->close();
        $booking->wait();
        $sync->wait();
        expect($booking->getExitCode())->toBe(0)
            ->and($sync->getExitCode())->toBe(0)->and($sync->getOutput())->toContain('applied')
            ->and((int) $db->fetchOne('SELECT price_minor FROM content_test_booking'))->toBe(19900);
        $known = (new EventConditionsProvider($db))->withLocked(Fixture::EVENT, static fn (KnownConditions $c): KnownConditions => $c);
        expect($known->status)->toBe('hidden')->and($known->capacity)->toBe(1)
            ->and($known->priceMinor)->toBe(29900)->and($known->registrationIsOpen(new DateTimeImmutable('2029-01-01')))->toBeFalse();
    } finally {
        $input->close();
        $booking->stop();
        $sync->stop();
    }
});
