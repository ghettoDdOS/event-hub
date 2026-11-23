<?php

declare(strict_types=1);

use App\Module\Content\ContentSynchronizer;
use App\Module\Content\RescheduleCursor;
use App\Module\Content\RescheduleIntentReader;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    self::bootKernel();
});

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement('DELETE FROM content_outbox');
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL WHERE id=1');
});

/** @param list<array<string, mixed>> $items */
function applyRescheduleReadFixture(Connection $db, array $items): void
{
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
}

it('continues within one generation without consuming intents or losing their identity after restart', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $items = Fixture::items();
    $secondId = '00000000-0000-4000-8000-000000000004';
    $items[] = array_replace($items[2], ['id' => $secondId]);
    applyRescheduleReadFixture($db, $items);
    $reader = self::getContainer()->get(RescheduleIntentReader::class);
    expect($reader->read()->items)->toBe([]);
    $items[2]['startsAt'] = $items[3]['startsAt'] = '2030-01-02T12:00:00Z';
    applyRescheduleReadFixture($db, $items);

    $first = $reader->read(limit: 1);
    $intent = $first->items[0];
    expect($intent->source)->toBe('cms-content')
        ->and($intent->generation)->toBe(2)
        ->and($intent->eventId)->toBe(Fixture::EVENT)
        ->and($intent->previousStart)->toEqual(new DateTimeImmutable('2030-01-01T12:00:00Z'))
        ->and($intent->newStart)->toEqual(new DateTimeImmutable('2030-01-02T12:00:00Z'))
        ->and($first->nextCursor)->toEqual(new RescheduleCursor(2, Fixture::EVENT))
        ->and($reader->read(limit: 1))->toEqual($first);

    $worker = new Process([PHP_BINARY, 'tests/Support/content-process.php', 'read-reschedules', '2', Fixture::EVENT], dirname(__DIR__, 2));
    $worker->setTimeout(10);
    $worker->mustRun();
    $lines = explode("\n", trim($worker->getOutput()));
    expect(json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR))->toBe([
        ['source' => 'cms-content', 'generation' => 2, 'eventId' => $secondId,
            'previousStart' => '2030-01-01T12:00:00+00:00', 'newStart' => '2030-01-02T12:00:00+00:00'],
    ])->and($db->fetchOne('SELECT count(*) FROM content_outbox'))->toBe(2);
});

it('resumes after an empty tail and preserves the two transitions when start returns to A', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $items = Fixture::items();
    $reader = self::getContainer()->get(RescheduleIntentReader::class);
    expect($reader->read()->nextCursor)->toBeNull();
    applyRescheduleReadFixture($db, $items);
    $items[2]['startsAt'] = '2030-01-02T12:00:00Z';
    applyRescheduleReadFixture($db, $items);
    $first = $reader->read();
    $tail = $reader->read($first->nextCursor);
    expect($tail->items)->toBe([])->and($tail->nextCursor)->toEqual($first->nextCursor);

    $items[2]['startsAt'] = '2030-01-01T12:00:00Z';
    applyRescheduleReadFixture($db, $items);
    $next = $reader->read($tail->nextCursor);
    expect($next->nextCursor)->toEqual(new RescheduleCursor(3, Fixture::EVENT))
        ->and($next->items)->toHaveCount(1)
        ->and($next->items[0]->source)->toBe($first->items[0]->source)
        ->and($next->items[0]->previousStart)->toEqual(new DateTimeImmutable('2030-01-02T12:00:00Z'))
        ->and($next->items[0]->newStart)->toEqual(new DateTimeImmutable('2030-01-01T12:00:00Z'))
        ->and($reader->read(limit: 1))->toEqual($first)
        ->and($reader->read($next->nextCursor)->items)->toBe([]);
});

it('enforces the 100 intent page limit and rejects invalid cursors', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement("INSERT INTO content_outbox (generation,event_id,previous_start,new_start)
        SELECT n, ?, TIMESTAMPTZ '2030-01-01 12:00:00Z', TIMESTAMPTZ '2030-01-02 12:00:00Z' FROM generate_series(1,101) n",
        [Fixture::EVENT]);
    $reader = self::getContainer()->get(RescheduleIntentReader::class);
    $page = $reader->read();
    expect($page->items)->toHaveCount(100)
        ->and($page->nextCursor)->toEqual(new RescheduleCursor(100, Fixture::EVENT))
        ->and($reader->read($page->nextCursor)->items[0]->generation)->toBe(101)
        ->and(fn () => $reader->read(limit: 101))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->read(limit: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RescheduleCursor(0, Fixture::EVENT))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RescheduleCursor(1, 'invalid'))->toThrow(InvalidArgumentException::class);
});
