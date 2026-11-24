<?php

declare(strict_types=1);

use App\Module\Content\ContentReadProvider;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\GenerationChanged;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Module\Content\UnknownEvent;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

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
function applyContentReadFixture(Connection $db, array $items): void
{
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
}

it('pages accepted events in UUID order including internal hidden documents', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $items = Fixture::items();
    $hidden = '00000000-0000-4000-8000-000000000004';
    $items[] = array_replace($items[2], ['id' => $hidden, 'status' => 'hidden', 'title' => ['ru' => 'Перенесённое', 'en' => 'Rescheduled']]);
    applyContentReadFixture($db, $items);

    $reader = self::getContainer()->get(ContentReadProvider::class);
    $first = $reader->page('event', limit: 1);
    expect($first->generation)->toBe(1)
        ->and(array_column($first->documents, 'id'))->toBe([Fixture::EVENT])
        ->and($first->nextAfter)->toBe(Fixture::EVENT)
        ->and($reader->page('event', limit: 1))->toEqual($first);

    $next = $reader->page('event', limit: 1, after: $first->nextAfter, expectedGeneration: $first->generation);
    expect($next->generation)->toBe(1)
        ->and(array_column($next->documents, 'id'))->toBe([$hidden])
        ->and($next->documents[0]['status'])->toBe('hidden')
        ->and($next->documents[0]['title'])->toMatchArray(['ru' => 'Перенесённое', 'en' => 'Rescheduled'])
        ->and($next->nextAfter)->toBeNull()
        ->and($reader->page('speaker', expectedGeneration: 1)->documents)->toBe([]);
});

it('reads an event and bounded batches of its relations at the same generation', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $items = Fixture::items();
    $speaker = '00000000-0000-4000-8000-000000000004';
    $topic = '00000000-0000-4000-8000-000000000005';
    $items[2]['speakerIds'] = [$speaker];
    $items[2]['topicIds'] = [$topic];
    $items[] = ['kind' => 'speaker', 'id' => $speaker, 'name' => ['ru' => 'Спикер', 'en' => 'Speaker'],
        'biography' => null, 'position' => null, 'photo' => null];
    $items[] = ['kind' => 'topic', 'id' => $topic, 'name' => ['ru' => 'Тема', 'en' => 'Topic']];
    applyContentReadFixture($db, [$items[0], $items[4], $items[1], $items[3], $items[2]]);

    $reader = self::getContainer()->get(ContentReadProvider::class);
    $event = $reader->event(Fixture::EVENT);
    expect($event->generation)->toBe(1)
        ->and($event->document['venueId'])->toBe(Fixture::VENUE)
        ->and($event->document['speakerIds'])->toBe([$speaker])
        ->and($event->document['topicIds'])->toBe([$topic]);
    $venues = $reader->batch('venue', [Fixture::VENUE, Fixture::CITY, Fixture::VENUE], $event->generation);
    expect($venues->generation)->toBe($event->generation)
        ->and(array_column($venues->documents, 'id'))->toBe([Fixture::VENUE])
        ->and($venues->documents[0]['cityId'])->toBe(Fixture::CITY)
        ->and($reader->batch('city', [Fixture::CITY], $event->generation)->documents[0]['id'])->toBe(Fixture::CITY)
        ->and($reader->batch('speaker', [$speaker], $event->generation)->documents[0]['name'])->toMatchArray(['ru' => 'Спикер', 'en' => 'Speaker'])
        ->and($reader->batch('topic', [$topic], $event->generation)->documents[0]['id'])->toBe($topic);
});

it('rejects unknown events, oversized reads and continuation without a generation', function (): void {
    $reader = self::getContainer()->get(ContentReadProvider::class);
    expect($reader->page('event')->generation)->toBe(0)
        ->and($reader->batch('city', [])->documents)->toBe([])
        ->and(fn () => $reader->event(Fixture::EVENT))->toThrow(UnknownEvent::class)
        ->and(fn () => $reader->event('invalid'))->toThrow(UnknownEvent::class)
        ->and(fn () => $reader->page('event', limit: 101))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->page('event', limit: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->page('unknown'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->page('event', after: Fixture::EVENT))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->page('event', expectedGeneration: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->page('event', after: 'invalid', expectedGeneration: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->batch('speaker', ['invalid']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->batch('speaker', array_fill(0, 101, Fixture::EVENT)))->toThrow(InvalidArgumentException::class);
});

it('reads only committed generations and rejects stale continuation even for empty results', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $items = Fixture::items();
    applyContentReadFixture($db, $items);
    $reader = self::getContainer()->get(ContentReadProvider::class);
    $first = $reader->page('event');

    $writer = DriverManager::getConnection($db->getParams());
    $writer->beginTransaction();
    try {
        $writer->executeStatement('UPDATE content_sync_state SET generation=2 WHERE id=1');
        $writer->executeStatement('UPDATE content_document SET generation=2');
        $writer->executeStatement("UPDATE content_document SET document=jsonb_set(document, '{name,en}', '\"New venue\"') WHERE id=?", [Fixture::VENUE]);
        expect($reader->event(Fixture::EVENT, $first->generation)->generation)->toBe(1)
            ->and($reader->batch('venue', [Fixture::VENUE], $first->generation)->documents[0]['name']['en'])->toBe('Title');
        $writer->commit();
    } finally {
        if ($writer->isTransactionActive()) {
            $writer->rollBack();
        }
        $writer->close();
    }

    expect(fn () => $reader->page('event', after: Fixture::EVENT, expectedGeneration: 1))->toThrow(GenerationChanged::class)
        ->and(fn () => $reader->event(Fixture::EVENT, 1))->toThrow(GenerationChanged::class)
        ->and(fn () => $reader->batch('venue', [], 1))->toThrow(GenerationChanged::class)
        ->and($reader->batch('venue', [Fixture::VENUE], 2)->documents[0]['name']['en'])->toBe('New venue')
        ->and($reader->event(Fixture::EVENT)->generation)->toBe(2);
});
