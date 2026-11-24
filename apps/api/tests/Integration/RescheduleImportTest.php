<?php

declare(strict_types=1);

use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use App\Module\Booking\Service\FanoutReschedule;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\RescheduleIntentReader;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Tests\Support\BackgroundProbe;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Process;

/** @param list<array<string, mixed>> $items */
function applyImportSnapshot(Connection $db, array $items): void
{
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'test-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
}

function rescheduleImportProcess(int $limit): Process
{
    return rescheduleConsole('app:booking:import-reschedules', (string) $limit);
}

function rescheduleConsole(string ...$args): Process
{
    $process = new Process([PHP_BINARY, 'bin/console', ...$args, '--env=test', '--no-interaction'], dirname(__DIR__, 2), timeout: 10);
    $process->run();

    return $process;
}

beforeEach(function (): void {
    self::bootKernel();
});

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $notices = "SELECT id FROM notification_delivery WHERE kind = 'booking.rescheduled'";
    $db->executeStatement("DELETE FROM background_delivery WHERE intent_id IN (
        SELECT id FROM background_outbox WHERE message_type = 'booking.reschedule' OR reference_id IN ($notices))");
    $db->executeStatement("DELETE FROM background_outbox WHERE reference_id IN ($notices)");
    $db->executeStatement("DELETE FROM notification_delivery WHERE kind = 'booking.rescheduled'");
    $db->executeStatement("DELETE FROM background_outbox WHERE message_type = 'booking.reschedule'");
    if ($db->createSchemaManager()->tablesExist(['booking_reschedule_recipient'])) {
        $db->executeStatement('DELETE FROM booking_reschedule_recipient');
    }
    if ($db->createSchemaManager()->tablesExist(['booking_reschedule_receipt'])) {
        $db->executeStatement('DELETE FROM booking_reschedule_receipt');
    }
    $orderIds = "SELECT b.id FROM booking_order b JOIN identity_account a ON a.id=b.owner_id WHERE a.email_key LIKE '%@reschedule-test.example.test'";
    $db->executeStatement("DELETE FROM booking_cancellation WHERE order_id IN ($orderIds)");
    $registrations = "SELECT id FROM booking_registration WHERE order_id IN ($orderIds)";
    $db->executeStatement("DELETE FROM booking_registration_period WHERE registration_id IN ($registrations)");
    $db->executeStatement("DELETE FROM booking_registration WHERE order_id IN ($orderIds)");
    $db->executeStatement("DELETE FROM booking_order WHERE id IN ($orderIds)");
    $db->executeStatement("DELETE FROM identity_account WHERE email_key LIKE '%@reschedule-test.example.test'");
    $db->executeStatement('DELETE FROM content_outbox');
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL WHERE id=1');
});

function rescheduleFanoutMessage(Connection $db, int $generation): BackgroundMessage
{
    $row = $db->fetchAssociative(<<<'SQL'
        SELECT o.id, r.id AS receipt_id FROM background_outbox o JOIN booking_reschedule_receipt r ON r.id=o.reference_id
        WHERE o.message_type='booking.reschedule' AND r.generation=? AND o.delivery_intent_id IS NULL
          AND NOT EXISTS (SELECT 1 FROM background_delivery d WHERE d.intent_id=o.id AND d.stage='completed')
        SQL, [$generation]);

    return new BackgroundMessage($row['id'], 'booking.reschedule', 1, $row['receipt_id']);
}

function seedReschedulePeriod(Connection $db, string $orderId, string $email, string $locale, int $from, ?int $to, ?string $id = null): string
{
    $id ??= $db->fetchOne(<<<'SQL'
        INSERT INTO booking_registration (order_id,event_id,email_key,delivery_email,display_name,locale,status,unit_price_minor,created_at,confirmed_at)
        VALUES (?,?,?,?, 'Period fixture',?,'confirmed',0,statement_timestamp(),statement_timestamp()) RETURNING id
        SQL, [$orderId, Fixture::EVENT, strtolower($email), $email, $locale]);
    $db->executeStatement(<<<'SQL'
        INSERT INTO booking_registration_period (registration_id,event_id,source,start_generation,end_generation,started_at,ended_at)
        SELECT ?,?,'cms-content',?,end_at.g,statement_timestamp(),CASE WHEN end_at.g IS NOT NULL THEN statement_timestamp() END
        FROM (SELECT CAST(? AS BIGINT) AS g) end_at
        SQL, [$id, Fixture::EVENT, $from, $to]);

    return $id;
}

it('fans out accepted A B A separately using the periods eligible then, with durable bounded continuation', function (): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    $items = Fixture::items();
    applyImportSnapshot($db, $items);
    $items[2]['startsAt'] = '2030-01-02T12:00:00Z';
    applyImportSnapshot($db, $items);
    $items[2]['startsAt'] = '2030-01-01T12:00:00Z';
    applyImportSnapshot($db, $items);
    ++$items[2]['capacity'];
    applyImportSnapshot($db, $items);
    expect(rescheduleImportProcess(100)->getExitCode())->toBe(0)
        ->and($container->has(FanoutReschedule::class))->toBeTrue();

    $ownerId = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key,delivery_email,display_name,password_hash,locale,email_verified_at)
        VALUES ('owner@reschedule-test.example.test','Owner@reschedule-test.example.test','Owner','fixture','ru',statement_timestamp()) RETURNING id
        SQL);
    $makeOrder = static fn (): string => $db->fetchOne(<<<'SQL'
        INSERT INTO booking_order (event_id,owner_id,status,currency,unit_price_minor,total_minor,participant_count,
            content_generation,event_starts_at,created_at,confirmed_at)
        VALUES (?,?,'confirmed','RUB',0,0,1,1,'2030-01-01T12:00:00Z',statement_timestamp(),statement_timestamp()) RETURNING id
        SQL, [Fixture::EVENT, $ownerId]);
    $closedBefore = seedReschedulePeriod($db, $makeOrder(), 'closed-before@example.test', 'en', 1, 1);
    $closedAfter = seedReschedulePeriod($db, $makeOrder(), 'closed-after@example.test', 'en', 1, 2);
    $db->executeStatement("UPDATE booking_registration SET status='cancelled', cancelled_at=statement_timestamp()
        WHERE id IN (?, ?)", [$closedBefore, $closedAfter]);
    $held = $db->fetchOne(<<<'SQL'
        INSERT INTO booking_order (event_id,owner_id,status,currency,unit_price_minor,total_minor,participant_count,
            content_generation,event_starts_at,created_at,hold_expires_at)
        VALUES (?,?,'held','RUB',100,100,1,1,'2030-01-01T12:00:00Z',statement_timestamp(),
            statement_timestamp() + INTERVAL '900 seconds') RETURNING id
        SQL, [Fixture::EVENT, $ownerId]);
    $db->executeStatement(<<<'SQL'
        INSERT INTO booking_cancellation (id,order_id,cancelled_at,refund_decision)
        SELECT gen_random_uuid(),r.order_id,statement_timestamp(),'notApplicable'
        FROM booking_registration r WHERE r.id=?
        SQL, [$closedAfter]);
    $financialState = static fn (): array => [
        $db->fetchAssociative('SELECT status, total_minor, hold_expires_at FROM booking_order WHERE id=?', [$held]),
        $db->fetchAssociative('SELECT cancelled_at,refund_decision FROM booking_cancellation WHERE order_id=(SELECT order_id FROM booking_registration WHERE id=?)', [$closedAfter]),
    ];
    $originalFinancialState = $financialState();
    seedReschedulePeriod($db, $makeOrder(), 'new-after@example.test', 'ru', 2, null);
    $origin = $makeOrder();
    $restored = seedReschedulePeriod($db, $origin, 'restored@example.test', 'en', 1, 1);
    seedReschedulePeriod($db, $origin, 'restored@example.test', 'en', 2, null, $restored);
    seedReschedulePeriod($db, $makeOrder(), 'owner@reschedule-test.example.test', 'en', 1, null);
    for ($i = 0; $i < 50; ++$i) {
        seedReschedulePeriod($db, $makeOrder(), "colleague-$i@example.test", 'en', 1, null);
    }
    $delivery = new Delivery($db);
    $handler = $container->get(FanoutReschedule::class);
    $first = rescheduleFanoutMessage($db, 2);
    $claim = $delivery->claim('jobs', $first->intentId, 'fanout-first', 30);
    $db->executeStatement("ALTER TABLE background_outbox ADD CONSTRAINT reschedule_test_rollback CHECK (message_type <> 'notification.send')");
    try {
        expect($handler->handle($first, $claim))->toBe(DeliveryError::Retryable)
            ->and($db->fetchOne('SELECT fanout_after_id FROM booking_reschedule_receipt WHERE id = ?', [$first->referenceId]))->toBe(0)
            ->and($db->fetchOne("SELECT count(*) FROM notification_delivery WHERE kind='booking.rescheduled'"))->toBe(0);
    } finally {
        $db->executeStatement('ALTER TABLE background_outbox DROP CONSTRAINT reschedule_test_rollback');
    }

    expect($handler->handle($first, $claim))->toBeNull()
        ->and($db->fetchOne('SELECT fanout_after_id FROM booking_reschedule_receipt WHERE id = ?', [$first->referenceId]))->toBeGreaterThan(0)
        ->and($db->fetchOne('SELECT fanout_completed_at FROM booking_reschedule_receipt WHERE id = ?', [$first->referenceId]))->toBeNull();
    $db->executeStatement("UPDATE identity_account SET locale='en' WHERE id = ?", [$ownerId]);
    $continuation = rescheduleFanoutMessage($db, 2);
    expect(rescheduleConsole('app:background:setup')->getExitCode())->toBe(0);
    $jobs = BackgroundProbe::queue('eventhub.background.jobs');
    $notifications = BackgroundProbe::queue('eventhub.background.notification');
    try {
        for ($i = 0; $i < 10; ++$i) {
            expect(rescheduleConsole('app:background:relay-once')->getExitCode())->toBe(0);
            if (false !== $db->fetchOne('SELECT 1 FROM background_outbox WHERE id=? AND published_at IS NOT NULL', [$continuation->intentId])) {
                break;
            }
        }
        expect($db->fetchOne('SELECT 1 FROM background_outbox WHERE id=? AND published_at IS NOT NULL', [$continuation->intentId]))->toBe(1);
        $container->get(EventConditionsProvider::class)->withLocked(Fixture::EVENT, function () use ($db, $first): void {
            for ($i = 0; $i < 3; ++$i) {
                $worker = rescheduleConsole('app:booking:consume-reschedules', '--once');
                expect($worker->getExitCode())->toBe(0)
                    ->and(trim($worker->getOutput()))->toBe('Reschedule delivery settled.');
                if (null !== $db->fetchOne('SELECT fanout_completed_at FROM booking_reschedule_receipt WHERE id = ?', [$first->referenceId])) {
                    break;
                }
            }
            expect($db->fetchOne('SELECT fanout_completed_at FROM booking_reschedule_receipt WHERE id = ?', [$first->referenceId]))->toBeString();
        });
    } finally {
        $jobs->purge();
        $notifications->purge();
    }
    for ($i = 0; $i < 2 && 2 > $db->fetchOne('SELECT count(*) FROM booking_reschedule_receipt WHERE fanout_completed_at IS NOT NULL'); ++$i) {
        $message = rescheduleFanoutMessage($db, 3);
        expect($handler->handle($message, $delivery->claim('jobs', $message->intentId, 'fanout-next', 30)))->toBeNull();
    }
    expect($db->fetchOne('SELECT count(*) FROM booking_reschedule_receipt WHERE fanout_completed_at IS NOT NULL'))->toBe(2);
    $rows = $db->fetchAllAssociative(<<<'SQL'
        SELECT r.generation, n.recipient, n.locale, n.subject, n.body
        FROM booking_reschedule_receipt r JOIN notification_delivery n ON n.cause = 'booking-rescheduled:' || r.id::text
        WHERE n.recipient NOT LIKE 'colleague-%' ORDER BY r.generation, n.recipient
        SQL);
    expect(array_column($rows, 'recipient'))->toBe([
        'Owner@reschedule-test.example.test', 'closed-after@example.test',
        'Owner@reschedule-test.example.test', 'new-after@example.test', 'restored@example.test',
    ])->and(array_column($rows, 'locale'))->toBe(['ru', 'en', 'en', 'ru', 'en'])
        ->and($rows[0]['subject'])->toBe('Время мероприятия изменилось')
        ->and($rows[2]['subject'])->toBe('Event start time changed')
        ->and($rows[0]['body'])->toContain('2030-01-01T12:00:00+00:00', '2030-01-02T12:00:00+00:00')
        ->and($rows[2]['body'])->toContain('2030-01-02T12:00:00+00:00', '2030-01-01T12:00:00+00:00')
        ->and($db->fetchOne("SELECT count(*) FROM notification_delivery WHERE kind = 'booking.rescheduled'"))->toBe(105)
        ->and($financialState())->toBe($originalFinancialState);

    $receipts = rescheduleConsole('dbal:run-sql',
        'SELECT COUNT(*) FILTER (WHERE fanout_completed_at IS NULL) AS unfinished, COUNT(*) FILTER (WHERE fanout_completed_at IS NOT NULL) AS complete FROM public.booking_reschedule_receipt');
    $notices = rescheduleConsole('dbal:run-sql',
        "SELECT stage, COUNT(*) FROM public.notification_delivery WHERE kind = 'booking.rescheduled' GROUP BY stage");
    expect($receipts->getExitCode())->toBe(0)
        ->and($receipts->getOutput())->toContain('unfinished', 'complete')
        ->and($notices->getExitCode())->toBe(0)
        ->and($notices->getOutput())->toContain('pending', '105')->not->toContain('@');
});

it('imports committed transitions in bounded pages across independent worker processes without consuming the Content markers', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $items = Fixture::items();
    $second = '00000000-0000-4000-8000-000000000004';
    $items[] = array_replace($items[2], ['id' => $second]);
    applyImportSnapshot($db, $items);
    $items[2]['startsAt'] = $items[3]['startsAt'] = '2030-01-02T12:00:00Z';
    applyImportSnapshot($db, $items);
    $items[2]['startsAt'] = '2030-01-01T12:00:00Z';
    applyImportSnapshot($db, $items);
    $reader = self::getContainer()->get(RescheduleIntentReader::class);
    $original = $reader->read();
    expect($original->items)->toHaveCount(3);

    foreach ([1, 1, 1, 0] as $imported) {
        $process = rescheduleImportProcess(1);
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and(trim($process->getOutput()))->toBe("Imported $imported reschedule intents.");
    }

    $rows = $db->fetchAllAssociative(<<<'SQL'
        SELECT r.source, r.generation, r.event_id, r.previous_start::text, r.new_start::text, o.schema_version
        FROM booking_reschedule_receipt r
        JOIN background_outbox o ON o.reference_id = r.id AND o.message_type = 'booking.reschedule'
        ORDER BY r.generation, r.event_id
        SQL);
    expect($rows)->toBe([
        ['source' => 'cms-content', 'generation' => 2, 'event_id' => Fixture::EVENT, 'previous_start' => '2030-01-01 12:00:00+00', 'new_start' => '2030-01-02 12:00:00+00', 'schema_version' => 1],
        ['source' => 'cms-content', 'generation' => 2, 'event_id' => $second, 'previous_start' => '2030-01-01 12:00:00+00', 'new_start' => '2030-01-02 12:00:00+00', 'schema_version' => 1],
        ['source' => 'cms-content', 'generation' => 3, 'event_id' => Fixture::EVENT, 'previous_start' => '2030-01-02 12:00:00+00', 'new_start' => '2030-01-01 12:00:00+00', 'schema_version' => 1],
    ])->and($reader->read())->toEqual($original);
});

it('does not advance the import past a failed outbox insert and replays safely after rollback', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $items = Fixture::items();
    applyImportSnapshot($db, $items);
    $items[2]['startsAt'] = '2030-01-02T12:00:00Z';
    applyImportSnapshot($db, $items);

    $db->executeStatement("ALTER TABLE background_outbox ADD CONSTRAINT reschedule_import_test_reject CHECK (message_type <> 'booking.reschedule')");
    try {
        $failed = rescheduleImportProcess(100);
        expect($failed->getExitCode())->toBe(1)
            ->and(trim($failed->getOutput()))->toBe('booking_reschedule_import_failed')
            ->and($db->fetchOne('SELECT COUNT(*) FROM booking_reschedule_receipt'))->toBe(0);
    } finally {
        $db->executeStatement('ALTER TABLE background_outbox DROP CONSTRAINT reschedule_import_test_reject');
    }

    $retry = rescheduleImportProcess(100);
    expect($retry->getExitCode())->toBe(0, $retry->getErrorOutput())
        ->and(trim($retry->getOutput()))->toBe('Imported 1 reschedule intents.')
        ->and($db->fetchOne('SELECT COUNT(*) FROM booking_reschedule_receipt'))->toBe(1)
        ->and($db->fetchOne("SELECT COUNT(*) FROM background_outbox WHERE message_type = 'booking.reschedule'"))->toBe(1);
});
