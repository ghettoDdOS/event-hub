<?php

declare(strict_types=1);

use App\Module\Content\ContentSynchronizer;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Module\Content\SyncLease;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

beforeEach(function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement('DELETE FROM content_outbox');
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement("UPDATE content_sync_state SET generation=0,checksum=NULL,snapshot_id=NULL,source_created_at=NULL,
        last_attempt_at=NULL,last_success_at=NULL,result='never',duration_ms=NULL WHERE id=1");
});

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement('DELETE FROM content_outbox');
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement("UPDATE content_sync_state SET generation=0,checksum=NULL,snapshot_id=NULL,source_created_at=NULL,
        last_attempt_at=NULL,last_success_at=NULL,result='never',duration_ms=NULL WHERE id=1");
});

it('atomically applies a full snapshot and makes repeats idempotent', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot()), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    $sync = new ContentSynchronizer($db, $consumer, new SnapshotStore($db));
    expect($sync->once())->toBe('applied')->and($sync->once())->toBe('unchanged');
    $known = (new EventConditionsProvider($db))->known(Fixture::EVENT);
    expect($known->generation)->toBe(1)->and($known->priceMinor)->toBe(19900)
        ->and((int) $db->fetchOne('SELECT count(*) FROM content_document'))->toBe(3)
        ->and($db->fetchOne('SELECT result FROM content_sync_state WHERE id=1'))->toBe('unchanged');
});

it('preserves the old complete generation when transfer or integrity fails', function (string $fault): void {
    $db = self::getContainer()->get(Connection::class);
    $valid = new SnapshotConsumer(Fixture::client(Fixture::snapshot()), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    expect((new ContentSynchronizer($db, $valid, new SnapshotStore($db)))->once())->toBe('applied');
    $source = Fixture::snapshot();
    if ('missing_event' === $fault) {
        $source = Fixture::snapshot([]);
    } else {
        $source['pages'][1] .= ' ';
    }
    $invalid = new SnapshotConsumer(Fixture::client($source), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    expect((new ContentSynchronizer($db, $invalid, new SnapshotStore($db)))->once())->toBe('invalid_snapshot')
        ->and((new EventConditionsProvider($db))->known(Fixture::EVENT)->generation)->toBe(1)
        ->and((int) $db->fetchOne('SELECT count(*) FROM content_document'))->toBe(3);
})->with(['missing_event', 'broken_page']);

it('allows only one owner for the whole network and apply cycle', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $other = DriverManager::getConnection($db->getParams());
    $lease = SyncLease::acquire($other);
    expect($lease)->not->toBeNull();
    try {
        $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot()), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
        $sync = new ContentSynchronizer($db, $consumer, new SnapshotStore($db));
        expect($sync->once())->toBe('busy')->and($db->fetchOne('SELECT generation FROM content_sync_state WHERE id=1'))->toBe(0);
    } finally {
        $lease->release();
        $other->close();
    }
    expect($sync->once())->toBe('applied');
});

it('fences a stale owner after reconnect before applying staged data', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $lease = SyncLease::acquire($db);
    expect($lease)->not->toBeNull();
    $snapshot = (new SnapshotConsumer(Fixture::client(Fixture::snapshot()), new SnapshotSchema('https://cms.example.test'), 'service-read-key'))->load();
    $db->close();
    try {
        expect(fn () => (new SnapshotStore($db))->apply($snapshot, $lease))->toThrow(App\Module\Content\SyncFailure::class, 'lock_lost');
        expect($db->fetchOne('SELECT generation FROM content_sync_state WHERE id=1'))->toBe(0);
    } finally {
        $lease->release();
    }
});

it('does not create a generation for identical documents with different JSON bytes', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $source = Fixture::snapshot();
    $consumer = new SnapshotConsumer(Fixture::client($source), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
    foreach ($source['pages'] as $i => $bytes) {
        $source['pages'][$i] = $bytes = json_encode(json_decode($bytes, true, 32, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $source['manifest']['pages'][$i]['sha256'] = hash('sha256', $bytes);
    }
    $source['manifest']['checksum'] = hash('sha256', implode('', array_map(static fn (array $p): string => $p['sha256']."\n", $source['manifest']['pages'])));
    $consumer = new SnapshotConsumer(Fixture::client($source), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('unchanged')
        ->and((new EventConditionsProvider($db))->known(Fixture::EVENT)->generation)->toBe(1);
});

it('rejects application after the shared load and apply deadline', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot()), new SnapshotSchema('https://cms.example.test'), 'service-read-key', 0.05);
    $snapshot = $consumer->load();
    usleep(60000);
    $lease = SyncLease::acquire($db);
    try {
        expect(fn () => (new SnapshotStore($db))->apply($snapshot, $lease))->toThrow(App\Module\Content\SyncFailure::class, 'budget_exceeded');
        expect($db->fetchOne('SELECT generation FROM content_sync_state WHERE id=1'))->toBe(0);
    } finally {
        $lease->release();
    }
});

it('serializes independent sync processes throughout download and recovers after owner exit', function (): void {
    $input = new Symfony\Component\Process\InputStream();
    $first = new Symfony\Component\Process\Process([PHP_BINARY, 'tests/Support/content-process.php', 'sync-wait'], dirname(__DIR__, 2));
    $first->setInput($input);
    $first->setTimeout(15);
    $second = new Symfony\Component\Process\Process([PHP_BINARY, 'tests/Support/content-process.php', 'sync'], dirname(__DIR__, 2));
    $second->setTimeout(15);
    try {
        $first->start();
        expect($first->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'fetching')))->toBeTrue();
        $second->run();
        expect($second->getExitCode())->toBe(0)->and($second->getOutput())->toContain('busy')
            ->and(self::getContainer()->get(Connection::class)->fetchOne('SELECT generation FROM content_sync_state WHERE id=1'))->toBe(0);
        $input->write("continue\n");
        $input->close();
        $first->wait();
        expect($first->getExitCode())->toBe(0)->and($first->getOutput())->toContain('applied');
        $second->run();
        expect($second->getExitCode())->toBe(0)->and($second->getOutput())->toContain('unchanged');
    } finally {
        $input->close();
        $first->stop();
        $second->stop();
    }
});

it('releases the cycle fence after an actual worker crash without applying its staged snapshot', function (): void {
    $input = new Symfony\Component\Process\InputStream();
    $owner = new Symfony\Component\Process\Process([PHP_BINARY, 'tests/Support/content-process.php', 'sync-wait'], dirname(__DIR__, 2));
    $owner->setInput($input);
    $owner->setTimeout(10);
    $retry = new Symfony\Component\Process\Process([PHP_BINARY, 'tests/Support/content-process.php', 'sync'], dirname(__DIR__, 2));
    $retry->setTimeout(10);
    try {
        $owner->start();
        expect($owner->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'fetching')))->toBeTrue();
        $owner->signal(SIGKILL);
        try {
            $owner->wait();
        } catch (Symfony\Component\Process\Exception\ProcessSignaledException) {
        }
        expect(self::getContainer()->get(Connection::class)->fetchOne('SELECT generation FROM content_sync_state WHERE id=1'))->toBe(0);
        $retry->mustRun();
        expect($retry->getOutput())->toContain('applied');
    } finally {
        $input->close();
        $owner->stop();
        $retry->stop();
    }
});

it('keeps old known conditions through repeated failures and a process restart then reconciles final state', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $schema = new SnapshotSchema('https://cms.example.test');
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot()), $schema, 'service-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
    $db->executeStatement("UPDATE content_sync_state SET last_success_at=CURRENT_TIMESTAMP-INTERVAL '90 days' WHERE id=1");
    $http = new Symfony\Component\HttpClient\MockHttpClient(new Symfony\Component\HttpClient\Response\MockResponse('', ['http_code' => 503]));
    $failed = new ContentSynchronizer($db, new SnapshotConsumer($http, $schema, 'service-read-key'), new SnapshotStore($db));
    for ($attempt = 0; $attempt < 5; ++$attempt) {
        expect($failed->once())->toBe('upstream_unavailable');
    }
    $reader = new Symfony\Component\Process\Process([PHP_BINARY, 'tests/Support/content-process.php', 'known'], dirname(__DIR__, 2));
    $reader->mustRun();
    expect($reader->getOutput())->toContain('"generation":1', '"priceMinor":19900', '"status":"published"', '"open":true');
    $items = Fixture::items();
    $items[2]['priceMinor'] = 29900;
    $items[2]['capacity'] = 1;
    $items[2]['status'] = 'hidden';
    $items[2]['startsAt'] = '2030-01-03T12:00:00Z';
    $sync = new ContentSynchronizer($db, new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), $schema, 'service-read-key'), new SnapshotStore($db));
    expect($sync->once())->toBe('applied')->and($sync->once())->toBe('unchanged')
        ->and((new EventConditionsProvider($db))->known(Fixture::EVENT)->status)->toBe('hidden')
        ->and($db->fetchOne('SELECT count(*) FROM content_outbox'))->toBe(1);
    $intent = $db->fetchAssociative('SELECT previous_start,new_start FROM content_outbox');
    expect(new DateTimeImmutable($intent['previous_start']))->toEqual(new DateTimeImmutable('2030-01-01T12:00:00Z'))
        ->and(new DateTimeImmutable($intent['new_start']))->toEqual(new DateTimeImmutable('2030-01-03T12:00:00Z'));
});

it('accepts an initially empty complete snapshot but refuses stale source state or ID kind reuse', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $schema = new SnapshotSchema('https://cms.example.test');
    $sync = static fn (array $source): ContentSynchronizer => new ContentSynchronizer($db,
        new SnapshotConsumer(Fixture::client($source), $schema, 'service-read-key'), new SnapshotStore($db));
    expect($sync(Fixture::snapshot([]))->once())->toBe('applied')
        ->and($sync(Fixture::snapshot())->once())->toBe('applied');
    $source = Fixture::snapshot();
    $source['manifest']['createdAt'] = gmdate('Y-m-d\TH:i:s\Z', time() - 10);
    $source['manifest']['expiresAt'] = gmdate('Y-m-d\TH:i:s\Z', time() + 290);
    expect($sync($source)->once())->toBe('invalid_snapshot');
    $items = Fixture::items();
    $topic = array_replace($items[0], ['kind' => 'topic']);
    $items[0]['id'] = $items[1]['cityId'] = '00000000-0000-4000-8000-000000000004';
    $items[2]['topicIds'] = [Fixture::CITY];
    $reused = [$items[0], $topic, $items[1], $items[2]];
    $source = Fixture::snapshot($reused);
    expect(iterator_to_array((new SnapshotConsumer(Fixture::client($source), $schema, 'service-read-key'))->load()->documents()))->toBe($reused);
    expect($sync($source)->once())->toBe('invalid_snapshot')
        ->and((new EventConditionsProvider($db))->known(Fixture::EVENT)->generation)->toBe(2);
});
