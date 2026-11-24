<?php

declare(strict_types=1);

use App\Module\Content\ContentSynchronizer;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;

beforeEach(function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL WHERE id=1');
});

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    if (null !== $db->fetchOne("SELECT to_regclass('content_outbox')")) {
        $db->executeStatement('DELETE FROM content_outbox');
    }
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL WHERE id=1');
});

it('persists exactly one reschedule intent with the accepted transition and survives a repeat', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $schema = new SnapshotSchema('https://cms.example.test');
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot()), $schema, 'service-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
    expect((int) $db->fetchOne('SELECT count(*) FROM content_outbox'))->toBe(0);
    $items = Fixture::items();
    $items[2]['startsAt'] = '2030-01-02T12:00:00Z';
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), $schema, 'service-read-key');
    $sync = new ContentSynchronizer($db, $consumer, new SnapshotStore($db));
    expect($sync->once())->toBe('applied')->and($sync->once())->toBe('unchanged');
    $row = $db->fetchAssociative('SELECT generation,event_id,previous_start,new_start FROM content_outbox');
    expect((int) $row['generation'])->toBe(2)->and($row['event_id'])->toBe(Fixture::EVENT)
        ->and(new DateTimeImmutable($row['previous_start']))->toEqual(new DateTimeImmutable('2030-01-01T12:00:00Z'))
        ->and(new DateTimeImmutable($row['new_start']))->toEqual(new DateTimeImmutable('2030-01-02T12:00:00Z'));
    $db->close();
    self::ensureKernelShutdown();
    self::bootKernel();
    expect((int) self::getContainer()->get(Connection::class)->fetchOne('SELECT count(*) FROM content_outbox'))->toBe(1);
});

it('rolls back content and intent together when the SQL commit is rejected', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $schema = new SnapshotSchema('https://cms.example.test');
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot()), $schema, 'service-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
    $db->executeStatement("CREATE OR REPLACE FUNCTION content_test_fail_commit() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''controlled commit failure''; END'");
    try {
        $db->executeStatement('CREATE CONSTRAINT TRIGGER content_test_fail AFTER INSERT ON content_outbox DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION content_test_fail_commit()');
        $items = Fixture::items();
        $items[2]['startsAt'] = '2030-01-02T12:00:00Z';
        $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), $schema, 'service-read-key');
        $sync = new ContentSynchronizer($db, $consumer, new SnapshotStore($db));
        expect($sync->once())->toBe('storage_unavailable')
            ->and((new EventConditionsProvider($db))->known(Fixture::EVENT)->generation)->toBe(1)
            ->and((int) $db->fetchOne('SELECT count(*) FROM content_outbox'))->toBe(0);
    } finally {
        $db->executeStatement('DROP TRIGGER IF EXISTS content_test_fail ON content_outbox');
        $db->executeStatement('DROP FUNCTION content_test_fail_commit()');
    }
    expect($sync->once())->toBe('applied')->and((int) $db->fetchOne('SELECT count(*) FROM content_outbox'))->toBe(1);
});

it('keeps the committed transition through worker death before cycle acknowledgement', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $schema = new SnapshotSchema('https://cms.example.test');
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot()), $schema, 'service-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
    $input = new Symfony\Component\Process\InputStream();
    $worker = new Symfony\Component\Process\Process([PHP_BINARY, 'tests/Support/content-process.php', 'reschedule-commit-wait'], dirname(__DIR__, 2));
    $worker->setInput($input);
    $worker->setTimeout(15);
    try {
        $worker->start();
        expect($worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'committed')))->toBeTrue();
        $worker->signal(SIGKILL);
        try {
            $worker->wait();
        } catch (Symfony\Component\Process\Exception\ProcessSignaledException) {
        }
        $items = Fixture::items();
        $items[2]['startsAt'] = '2030-01-02T12:00:00Z';
        $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), $schema, 'service-read-key');
        expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('unchanged')
            ->and((new EventConditionsProvider($db))->known(Fixture::EVENT)->generation)->toBe(2)
            ->and($db->fetchOne('SELECT count(*) FROM content_outbox'))->toBe(1);
    } finally {
        $input->close();
        $worker->stop();
    }
});
