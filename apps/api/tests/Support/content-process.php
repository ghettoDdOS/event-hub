<?php

declare(strict_types=1);

use App\Module\Content\ContentSynchronizer;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\KnownConditions;
use App\Module\Content\RescheduleCursor;
use App\Module\Content\RescheduleIntent;
use App\Module\Content\RescheduleIntentReader;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Module\Content\SyncLease;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;

require dirname(__DIR__).'/bootstrap.php';
$kernel = new App\Kernel('test', true);
$kernel->boot();
$db = $kernel->getContainer()->get('test.service_container')->get(Connection::class);
$pid = $db->fetchOne('SELECT pg_backend_pid()');
fwrite(STDOUT, json_encode(['pid' => $pid], JSON_THROW_ON_ERROR)."\n");
fflush(STDOUT);
$mode = $argv[1] ?? '';
if ('booking' === $mode) {
    (new EventConditionsProvider($db))->withLocked(Fixture::EVENT, static function (KnownConditions $conditions) use ($db): void {
        if (!$conditions->registrationIsOpen(new DateTimeImmutable('2029-01-01T00:00:00Z'))) {
            throw new RuntimeException('closed');
        }
        fwrite(STDOUT, "locked\n");
        fflush(STDOUT);
        $decision = trim((string) fgets(STDIN));
        $db->executeStatement('INSERT INTO content_test_booking (event_id, price_minor) VALUES (?,?)', [$conditions->eventId, $conditions->priceMinor]);
        if ('commit' !== $decision) {
            throw new RuntimeException('rollback requested');
        }
    });
} elseif ('reschedule-commit-wait' === $mode) {
    $items = Fixture::items();
    $items[2]['startsAt'] = '2030-01-02T12:00:00Z';
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    $lease = SyncLease::acquire($db);
    (new SnapshotStore($db))->apply($consumer->load(), $lease);
    fwrite(STDOUT, "committed\n");
    fflush(STDOUT);
    fgets(STDIN);
    $lease->release();
} elseif ('known' === $mode) {
    $known = (new EventConditionsProvider($db))->known(Fixture::EVENT);
    fwrite(STDOUT, json_encode(['generation' => $known->generation, 'priceMinor' => $known->priceMinor,
        'status' => $known->status, 'open' => $known->registrationIsOpen(new DateTimeImmutable('2029-01-01'))], JSON_THROW_ON_ERROR)."\n");
} elseif ('read-reschedules' === $mode) {
    $page = (new RescheduleIntentReader($db))->read(new RescheduleCursor((int) $argv[2], $argv[3]), 1);
    $items = array_map(static fn (RescheduleIntent $intent): array => [
        'source' => $intent->source, 'generation' => $intent->generation, 'eventId' => $intent->eventId,
        'previousStart' => $intent->previousStart->format(DATE_ATOM), 'newStart' => $intent->newStart->format(DATE_ATOM),
    ], $page->items);
    fwrite(STDOUT, json_encode($items, JSON_THROW_ON_ERROR)."\n");
} elseif (in_array($mode, ['sync', 'sync-wait'], true)) {
    $items = Fixture::items();
    $items[2]['status'] = 'hidden';
    $items[2]['capacity'] = 1;
    $items[2]['priceMinor'] = 29900;
    $before = 'sync-wait' === $mode ? static function (string $method): void {
        if ('POST' === $method) {
            fwrite(STDOUT, "fetching\n");
            fflush(STDOUT);
            fgets(STDIN);
        }
    } : null;
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items), $before), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    fwrite(STDOUT, (new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once()."\n");
}
$db->close();
$kernel->shutdown();
