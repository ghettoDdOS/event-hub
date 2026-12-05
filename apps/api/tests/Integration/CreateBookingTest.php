<?php

declare(strict_types=1);

use App\Integration\Messaging\BackgroundAmqp;
use App\Integration\Messaging\PublishOutcome;
use App\Integration\Payment\GatewayPayments;
use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\DTO\DeliveryState;
use App\Module\Background\DTO\OutboxClaim;
use App\Module\Background\Repository\Delivery;
use App\Module\Background\Repository\Outbox;
use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\DTO\CancellationRequest;
use App\Module\Booking\Service\BookingAccess;
use App\Module\Booking\Service\BookingLifecycleNotices;
use App\Module\Booking\Service\BookingPayments;
use App\Module\Booking\Service\CancelBooking;
use App\Module\Booking\Service\CreateBooking;
use App\Module\Booking\Service\ScheduleBookingExpiry;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Module\Content\SyncDiagnostics;
use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Notification\Service\NotificationQueue;
use App\Module\Notification\Service\NotificationSender;
use App\Module\Notification\Service\ProofKeys;
use App\Module\Operations\Service\RetryOperation;
use App\Module\Payment\Service\ApplyPaymentState;
use App\Module\Payment\Service\CreatePayment;
use App\Module\Payment\Service\ExpireBooking;
use App\Module\Payment\Service\GatewayInbox;
use App\Module\Payment\Service\PaymentRefundIntent;
use App\Module\Payment\Service\ReconcileGatewayEvent;
use App\Module\Payment\Service\RefundPayment;
use App\Tests\Support\BackgroundProbe;
use App\Tests\Support\BookingSnapshotRace;
use App\Tests\Support\ContentHandoffFixture;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Container\ContainerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\Process\Process;

function applyBookingConditions(Connection $db, array $overrides = []): int
{
    $items = Fixture::items();
    $items[2] = array_replace($items[2], [
        'startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 7200),
        'registrationOpensAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200),
    ], $overrides);
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'test-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');

    return (new EventConditionsProvider($db))->known(Fixture::EVENT)->generation;
}

function createBookingOwner(Connection $db, string $name = 'owner', bool $verified = true): AccountPrincipal
{
    $email = $name.'@create-booking.example.test';
    $id = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        VALUES (?, ?, 'Booking fixture', 'fixture-hash', 'en', CASE WHEN ? THEN statement_timestamp() END)
        RETURNING id
        SQL, [$email, $email, $verified ? 'true' : 'false']);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'participant')", [$id]);

    return new AccountPrincipal($id, 1, 'Booking fixture', $verified, ['participant'], false);
}

function bookingInput(array $overrides = []): array
{
    return array_replace([
        'eventId' => Fixture::EVENT,
        'confirmedPriceMinor' => 0,
        'participants' => [
            ['name' => 'Pat', 'email' => 'Pat@booking.example.test'],
            ['name' => 'Lee', 'email' => 'Lee@booking.example.test', 'locale' => 'ru'],
            ['name' => 'Sam', 'email' => 'Sam@booking.example.test'],
        ],
    ], $overrides);
}

function bookingNotices(Connection $db): BookingLifecycleNotices
{
    return new BookingLifecycleNotices($db, new AccountAccess($db, new NativePasswordHasher()),
        new NotificationQueue($db, new Outbox($db), new ProofKeys('', [])), 'https://eventhub.example.test');
}

beforeEach(function (): void {
    self::bootKernel();
});

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $causes = <<<'SQL'
        SELECT notice.prefix || booking.id::text FROM booking_order booking
        CROSS JOIN (VALUES ('booking-confirmed:'), ('booking-paid:'), ('booking-expired:'), ('booking-late-unavailable:')) notice(prefix)
        WHERE booking.event_id = ?
        SQL;
    $causeParams = [Fixture::EVENT];
    if ($db->createSchemaManager()->tablesExist(['booking_cancellation'])) {
        $cancellations = 'SELECT c.id FROM booking_cancellation c JOIN booking_order b ON b.id = c.order_id WHERE b.event_id = ?';
        $causes .= " UNION ALL SELECT 'booking-cancelled:' || k.id::text FROM ($cancellations) k";
        $causeParams[] = Fixture::EVENT;
    }
    if ($db->createSchemaManager()->tablesExist(['payment_refund'])) {
        $causes .= " UNION ALL SELECT 'booking-refunded:' || f.id::text
            FROM payment_refund f JOIN payment_creation p ON p.id = f.payment_id
            JOIN booking_order b ON b.id = p.order_id WHERE b.event_id = ?";
        $causeParams[] = Fixture::EVENT;
    }
    $db->executeStatement("DELETE FROM background_delivery WHERE intent_id IN (
        SELECT o.id FROM background_outbox o JOIN notification_delivery n ON n.id = o.reference_id WHERE n.cause IN ($causes))", $causeParams);
    $db->executeStatement("DELETE FROM background_outbox WHERE reference_id IN (
        SELECT id FROM notification_delivery WHERE cause IN ($causes))", $causeParams);
    $db->executeStatement("DELETE FROM notification_delivery WHERE cause IN ($causes)", $causeParams);
    if (isset($cancellations)) {
        $db->executeStatement("DELETE FROM booking_cancellation_registration WHERE cancellation_id IN ($cancellations)", [Fixture::EVENT]);
        $db->executeStatement("DELETE FROM booking_cancellation WHERE id IN ($cancellations)", [Fixture::EVENT]);
    }
    if ($db->createSchemaManager()->tablesExist(['payment_refund'])) {
        $refunds = 'SELECT f.id FROM payment_refund f JOIN payment_creation p ON p.id = f.payment_id
            JOIN booking_order b ON b.id = p.order_id WHERE b.event_id = ?';
        $db->executeStatement("DELETE FROM background_delivery WHERE intent_id IN (
            SELECT id FROM background_outbox WHERE message_type = 'payment.refund' AND reference_id IN ($refunds))", [Fixture::EVENT]);
        $db->executeStatement("DELETE FROM background_outbox WHERE message_type = 'payment.refund' AND reference_id IN ($refunds)", [Fixture::EVENT]);
        $db->executeStatement("DELETE FROM payment_refund_allocation WHERE refund_id IN ($refunds)", [Fixture::EVENT]);
        $db->executeStatement("DELETE FROM payment_refund WHERE id IN ($refunds)", [Fixture::EVENT]);
    }
    if ($db->createSchemaManager()->tablesExist(['payment_creation'])) {
        $db->executeStatement("DELETE FROM background_delivery WHERE intent_id IN (
            SELECT o.id FROM background_outbox o JOIN payment_creation p ON p.id = o.reference_id
            JOIN booking_order b ON b.id = p.order_id WHERE b.event_id = ? AND o.message_type = 'payment.create')", [Fixture::EVENT]);
        $db->executeStatement("DELETE FROM background_outbox WHERE message_type = 'payment.create' AND reference_id IN (
            SELECT p.id FROM payment_creation p JOIN booking_order b ON b.id = p.order_id WHERE b.event_id = ?)", [Fixture::EVENT]);
        $db->executeStatement('DELETE FROM payment_creation WHERE order_id IN (SELECT id FROM booking_order WHERE event_id = ?)', [Fixture::EVENT]);
    }
    if ($db->createSchemaManager()->tablesExist(['booking_expiry_schedule'])) {
        $orders = 'SELECT id FROM booking_order WHERE event_id = ?';
        $db->executeStatement("DELETE FROM background_delivery WHERE intent_id IN (
            SELECT id FROM background_outbox WHERE message_type = 'booking.expire' AND reference_id IN ($orders))", [Fixture::EVENT]);
        $db->executeStatement("DELETE FROM background_outbox WHERE message_type = 'booking.expire' AND reference_id IN ($orders)", [Fixture::EVENT]);
        $db->executeStatement("DELETE FROM booking_expiry_schedule WHERE order_id IN ($orders)", [Fixture::EVENT]);
    }
    $gatewayEvents = "SELECT event_id FROM payment_gateway_inbox
        WHERE (convert_from(raw_body, 'UTF8')::jsonb->>'fixture') = 'payment-reconciliation'";
    $db->executeStatement("DELETE FROM background_delivery WHERE intent_id IN (
        SELECT id FROM background_outbox WHERE message_type = 'payment.gateway_event' AND reference_id IN ($gatewayEvents))");
    $db->executeStatement("DELETE FROM background_outbox WHERE message_type = 'payment.gateway_event' AND reference_id IN ($gatewayEvents)");
    $db->executeStatement("DELETE FROM payment_gateway_inbox WHERE event_id IN ($gatewayEvents)");
    $db->executeStatement("DELETE FROM command_receipt WHERE actor_id IN (
        SELECT id FROM identity_account WHERE email_key LIKE '%@create-booking.example.test')");
    $db->executeStatement("DELETE FROM operations_audit WHERE action = 'finance.retry' AND actor_account_id IN (
        SELECT id FROM identity_account WHERE email_key LIKE '%@create-booking.example.test')");
    $db->executeStatement('DELETE FROM booking_registration_period WHERE event_id = ?', [Fixture::EVENT]);
    $db->executeStatement('DELETE FROM booking_registration WHERE event_id = ?', [Fixture::EVENT]);
    $db->executeStatement('DELETE FROM booking_order WHERE event_id = ?', [Fixture::EVENT]);
    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id IN (
        SELECT id FROM identity_account WHERE email_key LIKE '%@create-booking.example.test')");
    $db->executeStatement("DELETE FROM identity_account WHERE email_key LIKE '%@create-booking.example.test'");
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('DELETE FROM content_outbox');
    $db->executeStatement('UPDATE content_sync_state SET generation=0, checksum=NULL, source_created_at=NULL WHERE id=1');
});

it('confirms three colleagues without accounts or owner participation and allows a second group for the same owner', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $generation = applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);
    $service = self::getContainer()->get(CreateBooking::class);
    $first = $service->place($owner, bookingInput(), 'first-group');
    $second = $service->place($owner, bookingInput(['participants' => [['name' => 'Other', 'email' => 'other@example.test']]]), 'second-group');

    expect($first['state'])->toBe(['status' => 'confirmed'])
        ->and($first['price'])->toBe(['unitPriceMinor' => 0, 'totalMinor' => 0, 'currency' => 'RUB'])
        ->and($first['orderId'])->not->toBe($second['orderId'])
        ->and((int) $db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$owner->id]))->toBe(2)
        ->and((int) $db->fetchOne("SELECT count(*) FROM identity_account WHERE email_key LIKE '%@booking.example.test'"))->toBe(0);
    expect($db->fetchAllAssociative(<<<'SQL'
        SELECT r.email_key, r.locale, r.status, r.confirmed_at IS NOT NULL AS confirmed,
               p.source, p.start_generation, p.end_generation
        FROM booking_registration r JOIN booking_registration_period p ON p.registration_id = r.id
        WHERE r.order_id = ? ORDER BY r.email_key
        SQL, [$first['orderId']]))->toBe([
        ['email_key' => 'lee@booking.example.test', 'locale' => 'ru', 'status' => 'confirmed', 'confirmed' => true, 'source' => 'cms-content', 'start_generation' => $generation, 'end_generation' => null],
        ['email_key' => 'pat@booking.example.test', 'locale' => 'en', 'status' => 'confirmed', 'confirmed' => true, 'source' => 'cms-content', 'start_generation' => $generation, 'end_generation' => null],
        ['email_key' => 'sam@booking.example.test', 'locale' => 'en', 'status' => 'confirmed', 'confirmed' => true, 'source' => 'cms-content', 'start_generation' => $generation, 'end_generation' => null],
    ]);
});

it('holds the paid group for exactly 900 seconds without confirming any attendee', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $generation = applyBookingConditions($db);
    $result = self::getContainer()->get(CreateBooking::class)->place(createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'paid-group');

    expect($result['state']['status'])->toBe('held')
        ->and($result['serverNow'])->toBe($result['createdAt'])
        ->and((new DateTimeImmutable($result['state']['holdExpiresAt']))->getTimestamp() - (new DateTimeImmutable($result['createdAt']))->getTimestamp())->toBe(900)
        ->and($result['price'])->toBe(['unitPriceMinor' => 19900, 'totalMinor' => 59700, 'currency' => 'RUB'])
        ->and((int) $db->fetchOne(<<<'SQL'
            SELECT count(*) FROM booking_registration r
            JOIN booking_registration_period p ON p.registration_id = r.id
            JOIN booking_order o ON o.id = r.order_id
            WHERE o.id = ? AND o.status = 'held' AND o.confirmed_at IS NULL
              AND r.status = 'held' AND r.confirmed_at IS NULL
              AND o.hold_expires_at = o.created_at + INTERVAL '900 seconds'
              AND p.source = 'cms-content' AND p.start_generation = ? AND p.end_generation IS NULL
            SQL, [$result['orderId'], $generation]))->toBe(3);
});

it('reports stale content separately while readiness and booking use their local dependencies', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $generation = applyBookingConditions($db);
    $db->executeStatement("UPDATE content_sync_state SET last_success_at = statement_timestamp() - INTERVAL '2 days' WHERE id = 1");
    $consumer = new SnapshotConsumer(HttpClient::create(), new SnapshotSchema('https://cms.example.test'),
        'isolated-test-read-key', origin: 'https://127.0.0.1:1');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('upstream_unavailable');
    $status = (new SyncDiagnostics($db))->status();
    expect($status['generation'])->toBe($generation)
        ->and($status['ageSeconds'])->toBeGreaterThanOrEqual(172800)
        ->and($status['result'])->toBe('upstream_unavailable');

    $ready = self::$kernel->handle(Request::create('/health/ready'));
    expect($ready->getStatusCode())->toBe(200)
        ->and($ready->headers->getCookies())->toBe([])
        ->and(json_decode($ready->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe(['status' => 'ready']);

    $order = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'booking-with-stale-content',
    );
    expect($order['state']['status'])->toBe('held')
        ->and($db->fetchOne('SELECT content_generation FROM booking_order WHERE id = ?', [$order['orderId']]))->toBe($generation);
});

it('schedules only due holds and releases the whole group while the provider is unreachable', function (): void {
    $db = self::getContainer()->get(Connection::class);
    $generation = applyBookingConditions($db);
    $order = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'scheduled-expiry',
    );
    $creation = paymentCreationMessage($db, $order['orderId']);
    $db->executeStatement("UPDATE payment_creation SET stage = 'started', provider_id = gen_random_uuid() WHERE id = ?", [$creation->referenceId]);
    expect(self::getContainer()->has(ScheduleBookingExpiry::class))->toBeTrue();
    $scheduler = self::getContainer()->get(ScheduleBookingExpiry::class);
    expect($scheduler->once(1))->toBe(0);
    $db->executeStatement("UPDATE booking_order SET created_at = statement_timestamp() - INTERVAL '900 seconds',
        hold_expires_at = statement_timestamp() WHERE id = ?", [$order['orderId']]);
    $afterReschedule = applyBookingConditions($db, ['startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 10800)]);
    expect($scheduler->once(1))->toBe(1)->and($scheduler->once(1))->toBe(0);
    $id = $db->fetchOne("SELECT id FROM background_outbox WHERE message_type = 'booking.expire' AND reference_id = ?", [$order['orderId']]);
    $message = new BackgroundMessage($id, 'booking.expire', 1, $order['orderId']);
    $delivery = new Delivery($db);
    $booking = new BookingPayments($db, new EventConditionsProvider($db));
    $calls = [];
    $http = new MockHttpClient(function (string $method) use ($db, &$calls): MockResponse {
        expect($db->isTransactionActive())->toBeFalse();
        $calls[] = $method;

        return new MockResponse('', ['http_code' => 503]);
    }, 'http://payment-gateway:8080');
    $expiry = new ExpireBooking($db, $delivery, $booking, new GatewayPayments($http, 'fixture-shop', 'fixture-secret', ''),
        new ApplyPaymentState($db, $booking, $delivery, new PaymentRefundIntent($db, new Outbox($db)), bookingNotices($db)),
        bookingNotices($db), new RequestStack());
    $claim = $delivery->claim('expiry', $id, 'expiry-test', 15);
    expect($expiry->handle($message, $claim))->toBeNull()
        ->and($calls)->toBe(['GET'])
        ->and($delivery->state('expiry', $id))->toBe(DeliveryState::Completed)
        ->and($db->fetchOne("SELECT count(*) FROM booking_order WHERE id = ? AND status = 'expired' AND expired_at >= hold_expires_at",
            [$order['orderId']]))->toBe(1)
        ->and($db->fetchOne(<<<'SQL'
            SELECT count(*) FROM booking_registration r
            JOIN booking_registration_period p ON p.registration_id = r.id
            WHERE r.order_id = ? AND r.status = 'expired' AND p.start_generation = ? AND p.end_generation = ?
            SQL, [$order['orderId'], $generation, $afterReschedule]))->toBe(3)
        ->and($db->fetchOne('SELECT provider_id IS NOT NULL FROM payment_creation WHERE id = ?', [$creation->referenceId]))->toBeTrue();
    expect($db->fetchAllAssociative('SELECT locale, count(*) AS notices FROM notification_delivery WHERE cause = ? GROUP BY locale ORDER BY locale',
        ['booking-expired:'.$order['orderId']]))->toBe([['locale' => 'en', 'notices' => 3], ['locale' => 'ru', 'notices' => 1]]);
    $retry = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db, 'second'), bookingInput(['confirmedPriceMinor' => 19900]), 'booking-after-expiry',
    );
    expect($retry['state']['status'])->toBe('held');
});

it('keeps the places when a competing verified payment commits during expiry lookup', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $order = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'payment-racing-expiry',
    );
    $creation = paymentCreationMessage($db, $order['orderId']);
    $providerId = $db->fetchOne("UPDATE payment_creation SET stage = 'started', provider_id = gen_random_uuid()
        WHERE id = ? RETURNING provider_id", [$creation->referenceId]);
    $db->executeStatement("UPDATE booking_order SET created_at = statement_timestamp() - INTERVAL '900 seconds',
        hold_expires_at = statement_timestamp() WHERE id = ?", [$order['orderId']]);
    expect(self::getContainer()->get(ScheduleBookingExpiry::class)->once(1))->toBe(1);
    $id = $db->fetchOne("SELECT id FROM background_outbox WHERE message_type = 'booking.expire' AND reference_id = ?", [$order['orderId']]);
    $message = new BackgroundMessage($id, 'booking.expire', 1, $order['orderId']);
    $delivery = new Delivery($db);
    $booking = new BookingPayments($db, new EventConditionsProvider($db));
    $otherDb = DriverManager::getConnection($db->getParams());
    try {
        $http = new MockHttpClient(function (string $method) use ($db, $otherDb, $creation, $order, $providerId): MockResponse {
            expect($method)->toBe('GET')->and($db->isTransactionActive())->toBeFalse();
            $concurrent = new Delivery($otherDb);
            $claim = $concurrent->claim('payment', $creation->intentId, 'payment-winner', 15);
            $transitions = new ApplyPaymentState($otherDb, new BookingPayments($otherDb, new EventConditionsProvider($otherDb)), $concurrent,
                new PaymentRefundIntent($otherDb, new Outbox($otherDb)), bookingNotices($otherDb));
            expect($transitions->apply($order['orderId'], $providerId, $claim, ['status' => 'succeeded', 'redirect' => null]))
                ->toBeNull()->and($concurrent->state('payment', $creation->intentId))->toBe(DeliveryState::Completed);

            return new MockResponse('', ['http_code' => 503]);
        }, 'http://payment-gateway:8080');
        $expiry = new ExpireBooking($db, $delivery, $booking, new GatewayPayments($http, 'fixture-shop', 'fixture-secret', ''),
            new ApplyPaymentState($db, $booking, $delivery, new PaymentRefundIntent($db, new Outbox($db)), bookingNotices($db)),
            bookingNotices($db), new RequestStack());
        expect($expiry->handle($message, $delivery->claim('expiry', $id, 'expiry-loser', 15)))
            ->toBeNull()->and($delivery->state('expiry', $id))->toBe(DeliveryState::Completed)
            ->and($db->fetchOne(<<<'SQL'
                SELECT count(*) FROM booking_registration r
                JOIN booking_registration_period p ON p.registration_id = r.id
                WHERE r.order_id = ? AND r.status = 'confirmed' AND p.end_generation IS NULL
                SQL, [$order['orderId']]))->toBe(3);
    } finally {
        $otherDb->close();
    }
});

it('settles a due order on the dedicated RabbitMQ queue after a bounded real gateway timeout', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $order = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'expiry-gateway-fault',
    );
    $creation = paymentCreationMessage($db, $order['orderId']);
    $db->executeStatement("UPDATE payment_creation SET stage = 'started', provider_id = gen_random_uuid() WHERE id = ?", [$creation->referenceId]);
    $db->executeStatement("UPDATE booking_order SET created_at = statement_timestamp() - INTERVAL '900 seconds',
        hold_expires_at = statement_timestamp() WHERE id = ?", [$order['orderId']]);
    $console = static fn (string ...$args): Process => new Process(
        [PHP_BINARY, 'bin/console', '--env=test', ...$args], dirname(__DIR__, 2), timeout: 12,
    );
    $enqueued = $console('app:booking:schedule-expiry');
    $enqueued->mustRun();
    expect(trim($enqueued->getOutput()))->toBe('Scheduled 1 expiry tasks.');
    $id = $db->fetchOne("SELECT id FROM background_outbox WHERE message_type = 'booking.expire' AND reference_id = ?", [$order['orderId']]);
    $transport = new BackgroundAmqp(BackgroundProbe::dsn());
    $transport->setup();
    expect($transport->publish(new OutboxClaim($id, 'booking.expire', 1, $order['orderId'], 'expiry-test', 1)))->toBe(PublishOutcome::Confirmed);
    $gateway = HttpClient::create(['base_uri' => (string) getenv('GATEWAY_API_URL'), 'timeout' => 3, 'max_duration' => 3]);
    $chaos = $gateway->request('GET', '/_admin/chaos')->toArray();
    try {
        $gateway->request('PUT', '/_admin/chaos', ['json' => [
            'latency_max_ms' => 0, 'error_rate' => 0, 'timeout_rate' => 1, 'timeout_commit_rate' => 1, 'hang_seconds' => 10,
        ]])->getContent();
        $worker = $console('app:booking:consume-expiry', '--once');
        $started = microtime(true);
        $worker->mustRun();
        $duration = microtime(true) - $started;
        expect($duration)->toBeGreaterThan(2.5)->toBeLessThan(7);
        expect(trim($worker->getOutput()))->toBe('Expiry delivery settled.')
            ->and((new Delivery($db))->state('expiry', $id))->toBe(DeliveryState::Completed)
            ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$order['orderId']]))->toBe('expired');
    } finally {
        $gateway->request('PUT', '/_admin/chaos', ['json' => $chaos])->getContent();
    }
})->skip('1' !== getenv('API_TEST_PAYMENT_GATEWAY'), 'Requires a dedicated payment gateway with test controls.');

it('does not start an unattempted payment after the hold deadline or voluntary cancellation', function (string $reason): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $order = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'expired-before-create',
    );
    $message = paymentCreationMessage($db, $order['orderId']);
    match ($reason) {
        'expired' => $db->executeStatement("UPDATE booking_order SET created_at = statement_timestamp() - INTERVAL '900 seconds',
            hold_expires_at = statement_timestamp() WHERE id = ?", [$order['orderId']]),
        'cancelled' => $db->executeStatement("UPDATE booking_order SET status = 'cancelled',
            cancelled_at = statement_timestamp() WHERE id = ?", [$order['orderId']]),
    };

    expect(self::getContainer()->has(CreatePayment::class))->toBeTrue();
    $delivery = new Delivery($db);
    $claim = $delivery->claim('payment', $message->intentId, 'payment-test', 10);
    expect(self::getContainer()->get(CreatePayment::class)->handle($message, $claim))->toBeNull()
        ->and($delivery->state('payment', $message->intentId))->toBe(DeliveryState::Completed)
        ->and($db->fetchOne('SELECT stage FROM payment_creation WHERE id = ?', [$message->referenceId]))->toBe('skipped')
        ->and($db->fetchOne('SELECT provider_id FROM payment_creation WHERE id = ?', [$message->referenceId]))->toBeNull();
})->with(['expired', 'cancelled']);

it('stores only the exact gateway redirect for a payable hold with verified pending payment', function (string $origin, bool $expireDuringLookup, ?string $expected): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $order = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'gateway-redirect',
    );
    $message = paymentCreationMessage($db, $order['orderId']);
    $paymentId = '135eca36-fb5b-4642-a776-59afdbf294a9';
    $requests = [];
    $client = new MockHttpClient(function (string $method, string $url, array $options) use ($db, $order, $paymentId, $origin, $expireDuringLookup, &$requests): MockResponse {
        expect($db->isTransactionActive())->toBeFalse();
        $requests[] = [$method, $url];
        if ('POST' === $method) {
            expect($options['body'])->toBe($db->fetchOne("SELECT convert_from(request_bytes, 'UTF8') FROM payment_creation WHERE order_id = ?", [$order['orderId']]));
        } elseif ($expireDuringLookup) {
            $db->executeStatement("UPDATE booking_order SET created_at = statement_timestamp() - INTERVAL '900 seconds',
                hold_expires_at = statement_timestamp() WHERE id = ?", [$order['orderId']]);
        }

        return new MockResponse(json_encode([
            'id' => $paymentId, 'amount' => ['currency' => 'RUB', 'value' => '597.00'],
            'metadata' => ['order_id' => $order['orderId']],
            'status' => 'pending', 'paid' => false, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => $origin.'/pay/'.$paymentId],
        ], JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Type: application/json']]);
    }, 'http://payment-gateway:8080');
    $delivery = new Delivery($db);
    $booking = new BookingPayments($db, new EventConditionsProvider($db));
    $service = new CreatePayment($db, $delivery, $booking,
        new GatewayPayments($client, 'fixture-shop', 'fixture-secret', 'https://gateway.example.test'), new RequestStack(),
        new ApplyPaymentState($db, $booking, $delivery, new PaymentRefundIntent($db, new Outbox($db)), bookingNotices($db)));
    $claim = $delivery->claim('payment', $message->intentId, 'checked', 10);
    expect($service->handle($message, $claim))->toBeNull()
        ->and($requests)->toBe([['POST', 'http://payment-gateway:8080/v1/payments'], ['GET', 'http://payment-gateway:8080/v1/payments/'.$paymentId]])
        ->and($db->fetchAssociative('SELECT provider_status, redirect_url FROM payment_creation WHERE id = ?', [$message->referenceId]))
        ->toBe(['provider_status' => 'pending', 'redirect_url' => $expected]);
})->with([
    ['https://gateway.example.test', false, 'https://gateway.example.test/pay/135eca36-fb5b-4642-a776-59afdbf294a9'],
    ['https://gateway.example.test@outside.example.test', false, null],
    ['https://gateway.example.test:8443', false, null],
    ['https://gateway.example.test', true, null],
]);

it('does not bind a provider ID after another worker acquires the lease during the request', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $order = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'stale-payment-worker',
    );
    $message = paymentCreationMessage($db, $order['orderId']);
    $otherDb = DriverManager::getConnection($db->getParams());
    try {
        $client = new MockHttpClient(function (string $method) use ($db, $otherDb, $order, $message): MockResponse {
            expect($method)->toBe('POST')->and($db->isTransactionActive())->toBeFalse();
            (new EventConditionsProvider($otherDb))->withLocked(Fixture::EVENT, static function (): void {});
            $otherDb->executeStatement('UPDATE background_delivery SET lease_expires_at = clock_timestamp() WHERE intent_id = ?', [$message->intentId]);
            $successor = (new Delivery($otherDb))->claim('payment', $message->intentId, 'successor', 30);
            expect($successor->fencingToken)->toBe(2);

            return new MockResponse(json_encode([
                'id' => '135eca36-fb5b-4642-a776-59afdbf294a9',
                'amount' => ['currency' => 'RUB', 'value' => '597.00'],
                'metadata' => ['order_id' => $order['orderId']],
            ], JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Type: application/json']]);
        }, 'http://payment-gateway:8080');
        $delivery = new Delivery($db);
        $booking = new BookingPayments($db, new EventConditionsProvider($db));
        $service = new CreatePayment($db, $delivery, $booking,
            new GatewayPayments($client, 'fixture-shop', 'fixture-secret', 'https://gateway.example.test'), new RequestStack(),
            new ApplyPaymentState($db, $booking, $delivery, new PaymentRefundIntent($db, new Outbox($db)), bookingNotices($db)));
        expect($service->handle($message, $delivery->claim('payment', $message->intentId, 'stale', 10)))->toBeNull()
            ->and($delivery->state('payment', $message->intentId))->toBe(DeliveryState::Processing)
            ->and($db->fetchAssociative('SELECT stage, provider_id FROM payment_creation WHERE id = ?', [$message->referenceId]))
            ->toBe(['stage' => 'started', 'provider_id' => null]);
    } finally {
        $otherDb->close();
    }
});

it('recovers the same committed payment after a timeout and uses GET instead of the replay snapshot', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $order = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'gateway-timeout-commit',
    );
    $message = paymentCreationMessage($db, $order['orderId']);
    $base = (string) getenv('GATEWAY_API_URL');
    $client = HttpClient::create(['base_uri' => $base, 'timeout' => 3, 'max_duration' => 3]);
    $chaos = $client->request('GET', '/_admin/chaos')->toArray();
    $process = static fn (string $worker): Process => new Process(
        [PHP_BINARY, 'tests/Support/payment-creation-probe.php', $message->intentId, $message->referenceId, $worker],
        dirname(__DIR__, 2), timeout: 10,
    );
    try {
        $client->request('PUT', '/_admin/chaos', ['json' => [
            'latency_max_ms' => 0, 'error_rate' => 0, 'timeout_rate' => 1, 'timeout_commit_rate' => 1, 'hang_seconds' => 10,
        ]])->getContent();
        $first = $process('first');
        $first->mustRun();
        expect(trim($first->getOutput()))->toBe(DeliveryError::OutcomeUnknown->value)
            ->and($db->fetchOne('SELECT stage FROM payment_creation WHERE id = ?', [$message->referenceId]))->toBe('started')
            ->and($db->fetchOne('SELECT provider_id FROM payment_creation WHERE id = ?', [$message->referenceId]))->toBeNull();

        $client->request('PUT', '/_admin/chaos', ['json' => ['timeout_rate' => 0]])->getContent();
        $payments = static fn (): array => array_values(array_filter(
            $client->request('GET', '/_admin/state')->toArray()['payments'],
            static fn (array $payment): bool => ($payment['metadata']['order_id'] ?? null) === $order['orderId'],
        ));
        expect($payments())->toHaveCount(1);
        $providerId = $payments()[0]['id'];
        $client->request('POST', '/v1/test/payments/'.$providerId.'/succeed', ['auth_basic' => [
            (string) getenv('GATEWAY_SHOP_ID'), (string) getenv('GATEWAY_SECRET'),
        ]])->getContent();
        $reconciliation = self::getContainer()->get(ReconcileGatewayEvent::class);
        $delivery = new Delivery($db);
        $early = queuePaymentEvent($db, self::getContainer()->get(GatewayInbox::class), $order['orderId'], $providerId, 'payment.succeeded');
        $earlyClaim = $delivery->claim('payment', $early->intentId, 'early-webhook', 30);
        expect($reconciliation->handle($early, $earlyClaim))->toBe(DeliveryError::OutcomeUnknown)
            ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$order['orderId']]))->toBe('held');
        $db->executeStatement("UPDATE background_delivery SET lease_expires_at = clock_timestamp() WHERE consumer = 'payment' AND intent_id = ?",
            [$message->intentId]);
        $db->executeStatement("UPDATE booking_order SET created_at = statement_timestamp() - INTERVAL '900 seconds',
            hold_expires_at = statement_timestamp() WHERE id = ?", [$order['orderId']]);
        $retry = $process('restarted');
        $retry->mustRun();
        expect(trim($retry->getOutput()))->toBe('completed')
            ->and($db->fetchAssociative('SELECT provider_id, provider_status, redirect_url, stage FROM payment_creation WHERE id = ?',
                [$message->referenceId]))->toBe(['provider_id' => $providerId, 'provider_status' => 'succeeded', 'redirect_url' => null, 'stage' => 'verified'])
            ->and($payments())->toHaveCount(1)
            ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$order['orderId']]))->toBe('confirmed');
        $state = static fn (): array => $db->fetchAllAssociative(<<<'SQL'
            SELECT r.status, r.confirmed_at, p.start_generation, p.end_generation
            FROM booking_registration r JOIN booking_registration_period p ON p.registration_id = r.id
            WHERE r.order_id = ? ORDER BY r.id
            SQL, [$order['orderId']]);
        $confirmed = $state();
        expect($confirmed)->toHaveCount(3);
        foreach ($confirmed as $row) {
            expect($row['status'])->toBe('confirmed')->and($row['confirmed_at'])->not->toBeNull()->and($row['end_generation'])->toBeNull();
        }
        expect($reconciliation->handle($early, $earlyClaim))->toBeNull();
        $old = queuePaymentEvent($db, self::getContainer()->get(GatewayInbox::class), $order['orderId'], $providerId, 'payment.canceled');
        $oldClaim = $delivery->claim('payment', $old->intentId, 'out-of-order', 30);
        expect($reconciliation->handle($old, $oldClaim))->toBeNull()
            ->and($delivery->state('payment', $old->intentId))->toBe(DeliveryState::Completed)
            ->and($reconciliation->handle($old, $oldClaim))->toBeNull()
            ->and($state())->toBe($confirmed);
        foreach ([
            ['value' => '1.00'],
            ['currency' => 'USD'],
            ['order' => '00000000-0000-4000-8000-000000000001'],
        ] as $mismatch) {
            $bad = queuePaymentEvent($db, self::getContainer()->get(GatewayInbox::class),
                $order['orderId'], $providerId, 'payment.succeeded', $mismatch);
            expect($reconciliation->handle($bad, $delivery->claim('payment', $bad->intentId, 'mismatch', 30)))
                ->toBe(DeliveryError::Permanent)->and($state())->toBe($confirmed);
        }
    } finally {
        $client->request('PUT', '/_admin/chaos', ['json' => $chaos])->getContent();
    }
})->skip('1' !== getenv('API_TEST_PAYMENT_GATEWAY'), 'Requires a dedicated payment gateway with test controls.');

it('confirms once from the reconciled webhook even if the worker exits before acknowledging', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $order = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'lost-payment-ack',
    );
    $create = paymentCreationMessage($db, $order['orderId']);
    $client = HttpClient::create(['base_uri' => (string) getenv('GATEWAY_API_URL'), 'timeout' => 3, 'max_duration' => 3]);
    $chaos = $client->request('GET', '/_admin/chaos')->toArray();
    try {
        $client->request('PUT', '/_admin/chaos', ['json' => ['latency_max_ms' => 0, 'error_rate' => 0, 'timeout_rate' => 0]])->getContent();
        $delivery = new Delivery($db);
        expect(self::getContainer()->get(CreatePayment::class)->handle($create, $delivery->claim('payment', $create->intentId, 'create', 15)))
            ->toBeNull()->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$order['orderId']]))->toBe('held');
        $providerId = $db->fetchOne('SELECT provider_id FROM payment_creation WHERE id = ?', [$create->referenceId]);
        $client->request('POST', '/v1/test/payments/'.$providerId.'/succeed', ['auth_basic' => [
            (string) getenv('GATEWAY_SHOP_ID'), (string) getenv('GATEWAY_SECRET'),
        ]])->getContent();
        $message = queuePaymentEvent($db, self::getContainer()->get(GatewayInbox::class), $order['orderId'], $providerId, 'payment.succeeded');
        $amqp = new BackgroundAmqp(BackgroundProbe::dsn());
        $amqp->setup();
        expect($amqp->publish(new OutboxClaim(
            $message->intentId, $message->type, $message->schemaVersion, $message->referenceId, 'payment-test', 1,
        )))->toBe(PublishOutcome::Confirmed);
        $worker = static fn (string $mode): Process => new Process(
            [PHP_BINARY, 'tests/Support/payment-creation-probe.php', $message->intentId, $message->referenceId, 'webhook-worker', 'payment.gateway_event', $mode],
            dirname(__DIR__, 2), timeout: 10,
        );
        $first = $worker('lose-ack');
        expect($first->run())->toBe(17)->and($first->getOutput())->toBe('');
        $accepted = $db->fetchAssociative('SELECT status, confirmed_at FROM booking_order WHERE id = ?', [$order['orderId']]);
        expect($accepted['status'])->toBe('confirmed')->and($accepted['confirmed_at'])->not->toBeNull()
            ->and($delivery->state('payment', $message->intentId))->toBe(DeliveryState::Completed);
        $redelivery = $worker('replay');
        $redelivery->mustRun();
        expect(trim($redelivery->getOutput()))->toBe('already-completed')
            ->and($db->fetchAssociative('SELECT status, confirmed_at FROM booking_order WHERE id = ?', [$order['orderId']]))->toBe($accepted)
            ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE order_id = ? AND status = 'confirmed' AND confirmed_at = ?",
                [$order['orderId'], $accepted['confirmed_at']]))->toBe(3);
        $empty = $worker('replay');
        $empty->mustRun();
        expect(trim($empty->getOutput()))->toBe('empty');
    } finally {
        $client->request('PUT', '/_admin/chaos', ['json' => $chaos])->getContent();
    }
})->skip('1' !== getenv('API_TEST_PAYMENT_GATEWAY'), 'Requires a dedicated payment gateway with test controls.');

function queuePaymentEvent(Connection $db, GatewayInbox $inbox, string $orderId, string $providerId, string $type, array $overrides = []): BackgroundMessage
{
    $eventId = $db->fetchOne('SELECT gen_random_uuid()');
    $data = [
        'id' => $eventId, 'event' => $type, 'fixture' => 'payment-reconciliation',
        'object' => [
            'id' => $providerId,
            'amount' => ['currency' => $overrides['currency'] ?? 'RUB', 'value' => $overrides['value'] ?? '597.00'],
            'metadata' => ['order_id' => $overrides['order'] ?? $orderId],
        ],
    ];
    expect($inbox->accept($eventId, $type, json_encode($data, JSON_THROW_ON_ERROR)))->toBeTrue();
    $intent = $db->fetchOne("SELECT id FROM background_outbox WHERE message_type = 'payment.gateway_event' AND reference_id = ?", [$eventId]);

    return new BackgroundMessage($intent, 'payment.gateway_event', 1, $eventId);
}

function paymentCreationMessage(Connection $db, string $orderId): BackgroundMessage
{
    $row = $db->fetchAssociative("SELECT o.id, p.id AS operation FROM payment_creation p
        JOIN background_outbox o ON o.reference_id = p.id AND o.message_type = 'payment.create' WHERE p.order_id = ?", [$orderId]);

    return new BackgroundMessage($row['id'], 'payment.create', 1, $row['operation']);
}

function applyLateSuccess(ContainerInterface $container, Connection $db, string $orderId, string $providerId, string $worker): ?DeliveryError
{
    $inbox = $container->get(GatewayInbox::class);
    $message = queuePaymentEvent($db, $inbox, $orderId, $providerId, 'payment.succeeded');
    $claim = (new Delivery($db))->claim('payment', $message->intentId, $worker, 15);

    return $container->get(ApplyPaymentState::class)->apply(
        $orderId, $providerId, $claim, ['status' => 'succeeded', 'redirect' => null],
    );
}

it('restores the entire expired group at original price even when the event is withdrawn', function (string $status): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    $initial = applyBookingConditions($db);
    $orderId = self::getContainer()->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'late-restoration',
    )['orderId'];
    $providerId = expireBookingForLateSuccess($container, $db, $orderId);
    $last = applyBookingConditions($db, ['status' => $status, 'priceMinor' => 0, 'capacity' => 3,
        'registrationOpensAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]);

    expect(applyLateSuccess($container, $db, $orderId, $providerId, 'restorer'))->toBeNull()
        ->and(applyLateSuccess($container, $db, $orderId, $providerId, 'repeat'))->toBeNull()
        ->and($db->fetchAssociative('SELECT status, total_minor FROM booking_order WHERE id = ?', [$orderId]))
        ->toBe(['status' => 'confirmed', 'total_minor' => 59700])
        ->and($db->fetchAllAssociative(<<<'SQL'
            SELECT p.start_generation, p.end_generation, count(*) AS places
            FROM booking_registration_period p JOIN booking_registration r ON r.id = p.registration_id
            WHERE r.order_id = ? AND r.status = 'confirmed' AND r.expired_at IS NOT NULL
            GROUP BY p.start_generation, p.end_generation ORDER BY p.start_generation
            SQL, [$orderId]))->toBe([
            ['start_generation' => $initial, 'end_generation' => $initial, 'places' => 3],
            ['start_generation' => $last, 'end_generation' => null, 'places' => 3],
        ])
        ->and($db->fetchOne('SELECT count(*) FROM payment_refund WHERE provider_payment_id = ?', [$providerId]))->toBe(0);
    expect($db->fetchAllAssociative('SELECT locale, count(*) AS notices FROM notification_delivery WHERE cause = ? GROUP BY locale ORDER BY locale',
        ['booking-paid:'.$orderId]))->toBe([['locale' => 'en', 'notices' => 3], ['locale' => 'ru', 'notices' => 1]]);
})->with(['hidden', 'archived']);

it('reserves a single full compensation without reopening any places after late success', function (string $reason): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    applyBookingConditions($db);
    $book = self::getContainer()->get(CreateBooking::class);
    $owner = createBookingOwner($db);
    $orderId = $book->place($owner, bookingInput(['confirmedPriceMinor' => 19900]), 'late-compensation')['orderId'];
    $expectedState = 'expired';
    if ('capacity' === $reason) {
        $db->executeStatement("UPDATE identity_account SET locale = 'ru' WHERE id = ?", [$owner->id]);
    }
    if ('voluntary' === $reason) {
        $providerId = startBookingPaymentFixture($db, $orderId);
        expect($container->get(CancelBooking::class)
            ->cancel($owner, CancellationRequest::fromInput($orderId, ['scope' => 'whole']), 'voluntary-held')['refund'])
            ->toBe(['status' => 'awaitingPaymentResolution']);
        $expectedState = 'cancelled';
    } else {
        $providerId = expireBookingForLateSuccess($container, $db, $orderId);
        if ('duplicate' === $reason) {
            $book->place($owner, bookingInput(['confirmedPriceMinor' => 19900, 'participants' => [bookingInput()['participants'][0]]]), 'same-attendee');
        } elseif ('start' === $reason) {
            applyBookingConditions($db, ['startsAt' => gmdate('Y-m-d\TH:i:s\Z')]);
        } else {
            applyBookingConditions($db, ['capacity' => 2]);
        }
    }

    expect(applyLateSuccess($container, $db, $orderId, $providerId, 'compensate'))->toBeNull();
    if ('voluntary' !== $reason) {
        applyBookingConditions($db, ['priceMinor' => 0]);
    }
    expect(applyLateSuccess($container, $db, $orderId, $providerId, 'repeat'))->toBeNull()
        ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$orderId]))->toBe($expectedState)
        ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE order_id = ? AND status IN ('held','confirmed')", [$orderId]))->toBe(0)
        ->and($db->fetchOne('SELECT provider_status FROM payment_creation WHERE provider_id = ?', [$providerId]))->toBe('succeeded')
        ->and($db->fetchAllAssociative(<<<'SQL'
            SELECT f.amount_minor, f.reason, convert_from(f.request_bytes, 'UTF8') AS request, o.message_type,
                (SELECT count(*) FROM payment_refund_allocation WHERE refund_id = f.id) AS places
            FROM payment_refund f JOIN background_outbox o ON o.reference_id = f.id
            WHERE f.provider_payment_id = ?
            SQL, [$providerId]))->toBe([[
            'amount_minor' => 59700, 'reason' => 'compensation',
            'request' => '{"payment_id":"'.$providerId.'","amount":{"value":"597.00","currency":"RUB"}}',
            'message_type' => 'payment.refund', 'places' => 3,
        ]]);
    $notice = $db->fetchAssociative('SELECT recipient, locale, subject FROM notification_delivery WHERE cause = ?', ['booking-late-unavailable:'.$orderId]);
    expect($notice)->toBeArray()->and($notice['recipient'])->toBe('owner@create-booking.example.test');
    if ('capacity' === $reason) {
        expect($notice['locale'])->toBe('ru')->and($notice['subject'])->toBe('Место уже занято — деньги вернутся');
    } else {
        expect($notice['locale'])->toBe('en');
    }
    expect($db->fetchOne('SELECT count(*) FROM notification_delivery WHERE cause = ?', ['booking-late-unavailable:'.$orderId]))->toBe(1);
})->with(['capacity', 'duplicate', 'start', 'voluntary']);

it('orders the last three places between a late payment and an ordinary sale on separate connections', function (): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    applyBookingConditions($db, ['capacity' => 3]);
    $owner = createBookingOwner($db);
    $orderId = $container->get(CreateBooking::class)->place(
        $owner, bookingInput(['confirmedPriceMinor' => 19900]), 'late-race-original',
    )['orderId'];
    $providerId = expireBookingForLateSuccess($container, $db, $orderId);
    $message = queuePaymentEvent($db, $container->get(GatewayInbox::class), $orderId, $providerId, 'payment.succeeded');
    $saleInput = bookingInput(['confirmedPriceMinor' => 19900, 'participants' => [
        ['name' => 'New first', 'email' => 'new-first@booking.example.test'],
        ['name' => 'New second', 'email' => 'new-second@booking.example.test'],
        ['name' => 'New third', 'email' => 'new-third@booking.example.test'],
    ]]);
    [$late, $sale] = runBookingRace($db, [
        new Process([PHP_BINARY, 'tests/Support/payment-creation-probe.php', $message->intentId, $orderId, $providerId, 'late-success'],
            dirname(__DIR__, 2), timeout: 10),
        bookingProcess($owner, $saleInput, 'late-race-competing-sale'),
    ]);
    expect($late)->toBe(['lateResult' => null])
        ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE event_id = ? AND status IN ('held','confirmed')",
            [Fixture::EVENT]))->toBe(3);
    $refunds = $db->fetchOne('SELECT count(*) FROM payment_refund WHERE provider_payment_id = ?', [$providerId]);
    if (isset($sale['orderId'])) {
        expect($refunds)->toBe(1)
            ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$orderId]))->toBe('expired');
    } else {
        expect($sale)->toBe(['code' => 'INSUFFICIENT_CAPACITY'])
            ->and($refunds)->toBe(0)
            ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$orderId]))->toBe('confirmed');
    }
});

it('rolls back the late payment decision if the refund outbox write fails', function (): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    applyBookingConditions($db);
    $orderId = $container->get(CreateBooking::class)->place(
        createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'compensation-outbox',
    )['orderId'];
    $providerId = expireBookingForLateSuccess($container, $db, $orderId);
    applyBookingConditions($db, ['capacity' => 2]);
    $db->executeStatement("ALTER TABLE background_outbox ADD CONSTRAINT booking_test_refund_outbox CHECK (message_type <> 'payment.refund')");
    try {
        expect(applyLateSuccess($container, $db, $orderId, $providerId, 'failed'))->toBe(DeliveryError::Retryable)
            ->and($db->fetchOne('SELECT provider_status FROM payment_creation WHERE provider_id = ?', [$providerId]))->toBeNull()
            ->and($db->fetchOne('SELECT count(*) FROM payment_refund WHERE provider_payment_id = ?', [$providerId]))->toBe(0);
    } finally {
        $db->executeStatement('ALTER TABLE background_outbox DROP CONSTRAINT booking_test_refund_outbox');
    }
    expect(applyLateSuccess($container, $db, $orderId, $providerId, 'retry'))->toBeNull()
        ->and($db->fetchOne('SELECT count(*) FROM payment_refund WHERE provider_payment_id = ?', [$providerId]))->toBe(1);
});

function expireBookingForLateSuccess(ContainerInterface $container, Connection $db, string $orderId): string
{
    $providerId = startBookingPaymentFixture($db, $orderId);
    $db->executeStatement("UPDATE booking_order SET created_at = statement_timestamp() - INTERVAL '900 seconds',
        hold_expires_at = statement_timestamp() WHERE id = ?", [$orderId]);
    $booking = $container->get(BookingPayments::class);
    $booking->withLockedOrder($orderId, static function ($event) use ($booking, $orderId): void {
        $booking->expireHeldOrder($orderId, $event->generation);
    });

    return $providerId;
}

function startBookingPaymentFixture(Connection $db, string $orderId): string
{
    $creation = paymentCreationMessage($db, $orderId);

    return $db->fetchOne("UPDATE payment_creation SET stage = 'started', provider_id = gen_random_uuid()
        WHERE id = ? RETURNING provider_id", [$creation->referenceId]);
}

it('cancels only the verified attendees own place and lets the owner release the free remainder with CMS down', function (): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    $opened = applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);
    $attendee = createBookingOwner($db, 'attendee');
    $others = createBookingOwner($db, 'other');
    $orderId = $container->get(CreateBooking::class)->place($owner, bookingInput(['participants' => [
        ['name' => 'Attendee', 'email' => 'attendee@create-booking.example.test'],
        ['name' => 'Lee', 'email' => 'lee@booking.example.test', 'locale' => 'ru'],
    ]]), 'free-to-cancel')['orderId'];
    $myId = $db->fetchOne("SELECT id FROM booking_registration WHERE order_id = ? AND email_key LIKE 'attendee@%'", [$orderId]);
    $otherId = $db->fetchOne("SELECT id FROM booking_registration WHERE order_id = ? AND email_key LIKE 'lee@%'", [$orderId]);
    $cancel = $container->get(CancelBooking::class);
    $selection = static fn (string $id): CancellationRequest => CancellationRequest::fromInput($orderId, ['scope' => 'selected', 'registrationIds' => [$id]]);
    $whole = CancellationRequest::fromInput($orderId, ['scope' => 'whole']);
    expect(fn () => $cancel->cancel($others, $selection($myId), 'unauthorized'))->toThrow(BookingRejected::class, 'ORDER_NOT_FOUND')
        ->and(fn () => $cancel->cancel($attendee, $selection($otherId), 'wrong-place'))->toThrow(BookingRejected::class, 'ORDER_NOT_FOUND')
        ->and(fn () => $cancel->cancel($attendee, $whole, 'attendee-whole'))->toThrow(BookingRejected::class, 'ORDER_NOT_FOUND');

    $closed = applyBookingConditions($db, ['status' => 'hidden', 'priceMinor' => 0]);
    $upstream = new SnapshotConsumer(HttpClient::create(), new SnapshotSchema('https://cms.example.test'),
        'isolated-test-read-key', origin: 'https://127.0.0.1:1');
    expect((new ContentSynchronizer($db, $upstream, new SnapshotStore($db)))->once())->toBe('upstream_unavailable');
    $mine = $cancel->cancel($attendee, $selection($myId), 'attendee-cancel');
    expect($mine['releasedRegistrationIds'])->toBe([$myId])
        ->and($mine['refund'])->toBe(['status' => 'notApplicable'])
        ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$orderId]))->toBe('confirmed');
    $remainder = $cancel->cancel($owner, $whole, 'cancel-remainder');
    expect($remainder['releasedRegistrationIds'])->toBe([$otherId])
        ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$orderId]))->toBe('cancelled')
        ->and($cancel->cancel($attendee, $selection($myId), 'attendee-cancel'))->toBe($mine)
        ->and($db->fetchOne('SELECT count(*) FROM payment_creation WHERE order_id = ?', [$orderId]))->toBe(0)
        ->and($db->fetchOne(<<<'SQL'
            SELECT count(*) FROM booking_registration r JOIN booking_registration_period p ON p.registration_id = r.id
            WHERE r.order_id = ? AND p.start_generation = ? AND p.end_generation = ?
            SQL, [$orderId, $opened, $closed]))->toBe(2);
});

it('records the original partial refund and never revisits a prior late cancellation after rescheduling', function (): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    applyBookingConditions($db);
    $owner = createBookingOwner($db);
    $orderId = $container->get(CreateBooking::class)->place(
        $owner, bookingInput(['confirmedPriceMinor' => 19900]), 'paid-to-cancel',
    )['orderId'];
    $providerId = startBookingPaymentFixture($db, $orderId);
    expect(applyLateSuccess($container, $db, $orderId, $providerId, 'paid'))->toBeNull();
    $places = $db->fetchFirstColumn('SELECT id FROM booking_registration WHERE order_id = ? ORDER BY id', [$orderId]);
    $cancel = $container->get(CancelBooking::class);
    $late = CancellationRequest::fromInput($orderId, ['scope' => 'selected', 'registrationIds' => [$places[0]]]);
    $eligible = CancellationRequest::fromInput($orderId, ['scope' => 'selected', 'registrationIds' => [$places[2], $places[1]]]);
    $latePreview = $cancel->preview($owner, $eligible);
    expect($latePreview['refund'])->toBe(['status' => 'notEligible']);
    $lateResult = $cancel->cancel($owner, $late, 'late-no-refund');
    expect($lateResult['refund'])->toBe(['status' => 'notEligible'])
        ->and($db->fetchOne('SELECT count(*) FROM payment_refund WHERE provider_payment_id = ?', [$providerId]))->toBe(0);

    applyBookingConditions($db, ['startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 172800), 'priceMinor' => 35900]);
    expect(fn () => $cancel->cancel($owner, $eligible, 'eligible-refund', $latePreview['previewToken']))
        ->toThrow(BookingRejected::class, 'CANCELLATION_PREVIEW_STALE')
        ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE order_id = ? AND status = 'confirmed'", [$orderId]))->toBe(2)
        ->and($db->fetchOne('SELECT count(*) FROM payment_refund WHERE provider_payment_id = ?', [$providerId]))->toBe(0);
    $preview = $cancel->preview($owner, $eligible);
    expect($preview['refund'])->toBe(['status' => 'processing', 'amountMinor' => 39800]);
    $normalized = CancellationRequest::fromInput($orderId, ['registrationIds' => [$places[1], $places[2]], 'scope' => 'selected']);
    $accepted = $cancel->cancel($owner, $normalized, 'eligible-refund', $preview['previewToken']);
    expect($accepted['refund'])->toBe(['status' => 'processing'])
        ->and($accepted['releasedRegistrationIds'])->toBe([$places[1], $places[2]])
        ->and($cancel->cancel($owner, $late, 'late-no-refund'))->toBe($lateResult)
        ->and($cancel->cancel($owner, $eligible, 'eligible-refund', $preview['previewToken']))->toBe($accepted)
        ->and($db->fetchAllAssociative(<<<'SQL'
            SELECT f.amount_minor, f.cause_id, a.registration_id, a.amount_minor AS allocation, o.message_type
            FROM payment_refund f JOIN payment_refund_allocation a ON a.refund_id = f.id
            JOIN background_outbox o ON o.reference_id = f.id WHERE f.provider_payment_id = ? ORDER BY a.registration_id
            SQL, [$providerId]))->toBe([
            ['amount_minor' => 39800, 'cause_id' => $accepted['cancellationId'], 'registration_id' => $places[1], 'allocation' => 19900, 'message_type' => 'payment.refund'],
            ['amount_minor' => 39800, 'cause_id' => $accepted['cancellationId'], 'registration_id' => $places[2], 'allocation' => 19900, 'message_type' => 'payment.refund'],
        ]);
    applyBookingConditions($db, ['startsAt' => gmdate('Y-m-d\TH:i:s\Z'), 'priceMinor' => 35900]);
    expect($cancel->cancel($owner, $eligible, 'eligible-refund', $preview['previewToken']))->toBe($accepted);
});

it('rejects a preview one microsecond after the refund cutoff without an event change', function (): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    $cutoff = new DateTimeImmutable(gmdate('Y-m-d\TH:i:s\Z', time() + 7200));
    applyBookingConditions($db, ['startsAt' => $cutoff->modify('+24 hours')->format('Y-m-d\TH:i:s\Z')]);
    $owner = createBookingOwner($db);
    $order = $container->get(CreateBooking::class)->place(
        $owner, bookingInput(['confirmedPriceMinor' => 19900]), 'at-refund-cutoff',
    )['orderId'];
    $providerId = startBookingPaymentFixture($db, $order);
    expect(applyLateSuccess($container, $db, $order, $providerId, 'paid-at-cutoff'))->toBeNull();
    $cancel = $container->get(CancelBooking::class);
    $request = CancellationRequest::fromInput($order, ['scope' => 'whole']);
    $originalClock = Clock::get();
    $clock = new MockClock($cutoff);
    Clock::set($clock);
    try {
        $preview = $cancel->preview($owner, $request);
        expect($preview['refund'])->toBe(['status' => 'processing', 'amountMinor' => 59700]);
        $clock->modify('+1 microsecond');
        expect(fn () => $cancel->cancel($owner, $request, 'confirm-at-cutoff', $preview['previewToken']))
            ->toThrow(BookingRejected::class, 'CANCELLATION_PREVIEW_STALE')
            ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$order]))->toBe('confirmed')
            ->and($db->fetchOne('SELECT count(*) FROM booking_cancellation WHERE order_id = ?', [$order]))->toBe(0);
        $current = $cancel->preview($owner, $request);
        expect($current['refund'])->toBe(['status' => 'notEligible'])
            ->and($cancel->cancel($owner, $request, 'confirm-at-cutoff', $current['previewToken'])['refund'])->toBe($current['refund'])
            ->and($db->fetchOne('SELECT count(*) FROM payment_refund WHERE provider_payment_id = ?', [$providerId]))->toBe(0);
    } finally {
        Clock::set($originalClock);
    }
});

it('rechecks the preview once a concurrent payment releases the event lock', function (): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    applyBookingConditions($db, ['startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 172800)]);
    $owner = createBookingOwner($db);
    $order = $container->get(CreateBooking::class)->place(
        $owner, bookingInput(['confirmedPriceMinor' => 19900]), 'pay-before-confirmation',
    )['orderId'];
    $providerId = startBookingPaymentFixture($db, $order);
    $preview = $container->get(CancelBooking::class)->preview($owner, CancellationRequest::fromInput($order, ['scope' => 'whole']));
    expect($preview['refund'])->toBe(['status' => 'awaitingPaymentResolution']);
    $confirm = new Process([
        PHP_BINARY, 'tests/Support/booking-process.php', $owner->id, 'cancel-racing-payment', 'cancel', $order, $preview['previewToken'],
    ], dirname(__DIR__, 2), input: '{"scope":"whole"}', timeout: 10);
    $payments = $container->get(BookingPayments::class);
    try {
        $payments->withLockedOrder($order, static function () use ($db, $order, $payments, $confirm): void {
            $confirm->start();
            expect($confirm->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, "\n")))->toBeTrue();
            $pid = (int) trim($confirm->getOutput());
            $deadline = microtime(true) + 0.45;
            do {
                $waiting = $db->fetchOne('SELECT count(*) FROM pg_locks WHERE pid = ? AND NOT granted', [$pid]);
                if ($waiting > 0) {
                    break;
                }
                usleep(5000);
            } while (microtime(true) < $deadline);
            expect($waiting)->toBeGreaterThan(0);
            $db->executeStatement("UPDATE payment_creation SET stage = 'verified', provider_status = 'succeeded' WHERE order_id = ?", [$order]);
            $payments->confirmHeldOrder($order);
        });
        expect($confirm->wait())->toBe(0)
            ->and(json_decode(explode("\n", trim($confirm->getOutput()), 2)[1], true, flags: JSON_THROW_ON_ERROR))
            ->toBe(['code' => 'CANCELLATION_PREVIEW_STALE'])
            ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$order]))->toBe('confirmed')
            ->and($db->fetchOne('SELECT count(*) FROM booking_cancellation WHERE order_id = ?', [$order]))->toBe(0)
            ->and($db->fetchOne('SELECT count(*) FROM payment_refund WHERE provider_payment_id = ?', [$providerId]))->toBe(0);
    } finally {
        $confirm->stop();
    }
});

it('rejects a new cancellation at the accepted start without releasing an active place', function (): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    applyBookingConditions($db);
    $owner = createBookingOwner($db);
    $orderId = $container->get(CreateBooking::class)->place(
        $owner, bookingInput(['confirmedPriceMinor' => 19900]), 'locked-past-start',
    )['orderId'];
    applyBookingConditions($db, ['startsAt' => gmdate('Y-m-d\TH:i:s\Z')]);
    $whole = CancellationRequest::fromInput($orderId, ['scope' => 'whole']);
    expect(fn () => $container->get(CancelBooking::class)->cancel($owner, $whole, 'after-start'))
        ->toThrow(BookingRejected::class, 'CANCELLATION_CLOSED')
        ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE order_id = ? AND status = 'held'", [$orderId]))->toBe(3)
        ->and($db->fetchOne("SELECT count(*) FROM command_receipt WHERE actor_id = ? AND operation = 'booking.cancel'", [$owner->id]))->toBe(0);
});

it('reserves one refund when the owner and verified attendee concurrently cancel the same paid place', function (): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    applyBookingConditions($db, ['startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 172800)]);
    $owner = createBookingOwner($db);
    $attendee = createBookingOwner($db, 'attendee');
    $people = bookingInput()['participants'];
    $people[0]['email'] = 'attendee@create-booking.example.test';
    $orderId = $container->get(CreateBooking::class)->place($owner, bookingInput([
        'confirmedPriceMinor' => 19900, 'participants' => $people,
    ]), 'race-cancellation')['orderId'];
    $providerId = startBookingPaymentFixture($db, $orderId);
    $registration = $db->fetchOne("SELECT id FROM booking_registration WHERE order_id = ? AND email_key LIKE 'attendee@%'", [$orderId]);
    $input = ['scope' => 'selected', 'registrationIds' => [$registration]];
    expect(fn () => $container->get(CancelBooking::class)->cancel($attendee, CancellationRequest::fromInput($orderId, $input), 'not-yet'))
        ->toThrow(BookingRejected::class, 'ORDER_NOT_FOUND');
    expect(applyLateSuccess($container, $db, $orderId, $providerId, 'paid'))->toBeNull();

    $cancel = static fn (AccountPrincipal $who, string $key): Process => new Process(
        [PHP_BINARY, 'tests/Support/booking-process.php', $who->id, $key, 'cancel', $orderId],
        dirname(__DIR__, 2), input: json_encode($input, JSON_THROW_ON_ERROR), timeout: 10,
    );
    $results = runBookingRace($db, [$cancel($owner, 'race-owner'), $cancel($attendee, 'race-attendee')]);
    $accepted = array_values(array_filter($results, static fn (array $result): bool => isset($result['cancellationId'])));
    expect($accepted)->toHaveCount(1)
        ->and($accepted[0]['releasedRegistrationIds'])->toBe([$registration])
        ->and($results)->toContain(['code' => 'CANCELLATION_UNAVAILABLE_FOR_STATE'])
        ->and($db->fetchAssociative(<<<'SQL'
            SELECT count(*) AS refunds, sum(amount_minor)::bigint AS reserved FROM payment_refund WHERE provider_payment_id = ?
            SQL, [$providerId]))->toBe(['refunds' => 1, 'reserved' => 19900])
        ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE order_id = ? AND status = 'confirmed'", [$orderId]))->toBe(2)
        ->and($db->fetchOne("SELECT count(*) FROM notification_delivery WHERE cause = ? AND body LIKE '%being processed%'",
            ['booking-cancelled:'.$accepted[0]['cancellationId']]))->toBe(1);
});

it('commits cancellation and preserves its original refund and notices with broker SMTP and gateway all unreachable', function (): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    applyBookingConditions($db, ['startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 172800)]);
    $owner = createBookingOwner($db);
    $db->executeStatement("UPDATE identity_account SET locale = 'ru' WHERE id = ?", [$owner->id]);
    $orderId = $container->get(CreateBooking::class)->place(
        $owner, bookingInput(['confirmedPriceMinor' => 19900]), 'offline-cancellation',
    )['orderId'];
    $providerId = startBookingPaymentFixture($db, $orderId);
    expect(applyLateSuccess($container, $db, $orderId, $providerId, 'confirmed'))->toBeNull();

    $arguments = [PHP_BINARY, 'tests/Support/booking-process.php', $owner->id, 'offline', 'cancel', $orderId];
    $offline = new Process($arguments, dirname(__DIR__, 2), env: [
        'MESSENGER_TRANSPORT_DSN' => 'amqp://127.0.0.1:1/%2f/unavailable',
        'MAILER_DSN' => 'smtp://127.0.0.1:1',
        'GATEWAY_API_URL' => 'http://127.0.0.1:1',
    ], input: '{"scope":"whole"}', timeout: 10);
    $offline->mustRun();
    $result = json_decode(explode("\n", trim($offline->getOutput()), 2)[1], true, flags: JSON_THROW_ON_ERROR);
    $readLedger = static fn (): array => $db->fetchAllAssociative("SELECT provider_key, amount_minor, encode(request_hash, 'hex') AS digest
        FROM payment_refund WHERE provider_payment_id = ?", [$providerId]);
    $ledger = $readLedger();
    expect($result['refund'])->toBe(['status' => 'processing'])
        ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE order_id = ? AND status = 'cancelled'", [$orderId]))->toBe(3)
        ->and($ledger)->toHaveCount(1)
        ->and($ledger[0]['amount_minor'])->toBe(59700)
        ->and($db->fetchOne("SELECT count(*) FROM notification_delivery WHERE cause = ? AND stage = 'pending'",
            ['booking-cancelled:'.$result['cancellationId']]))->toBe(4)
        ->and($db->fetchOne("SELECT body FROM notification_delivery WHERE cause = ? AND recipient = 'owner@create-booking.example.test'",
            ['booking-cancelled:'.$result['cancellationId']]))->toContain('Возврат обрабатывается.')->not->toContain('Возврат выполнен');

    $retry = new Process($arguments, dirname(__DIR__, 2), input: '{"scope":"whole"}', timeout: 10);
    $retry->mustRun();
    expect(json_decode(explode("\n", trim($retry->getOutput()), 2)[1], true, flags: JSON_THROW_ON_ERROR))->toBe($result)
        ->and($readLedger())->toBe($ledger);
});

it('settles each durable refund once after the real gateway commits but loses the response', function (bool $compensation): void {
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    expect($container->has(RefundPayment::class))->toBeTrue();
    applyBookingConditions($db, ['startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 172800)]);
    $owner = createBookingOwner($db);
    $orderId = $container->get(CreateBooking::class)->place(
        $owner, bookingInput(['confirmedPriceMinor' => 19900]), 'real-refund',
    )['orderId'];
    $create = paymentCreationMessage($db, $orderId);
    $delivery = new Delivery($db);
    $gateway = HttpClient::create(['base_uri' => (string) getenv('GATEWAY_API_URL'), 'timeout' => 2, 'max_duration' => 2]);
    $chaos = $gateway->request('GET', '/_admin/chaos')->toArray();
    $workers = [];
    try {
        $gateway->request('PUT', '/_admin/chaos', ['json' => [
            'latency_max_ms' => 0, 'error_rate' => 0, 'timeout_rate' => 0, 'hang_seconds' => 10,
        ]])->getContent();
        expect($container->get(CreatePayment::class)->handle($create, $delivery->claim('payment', $create->intentId, 'create-refund-test', 15)))
            ->toBeNull();
        $providerId = $db->fetchOne('SELECT provider_id FROM payment_creation WHERE order_id = ?', [$orderId]);
        $cancel = $container->get(CancelBooking::class);
        if ($compensation) {
            expect($cancel->cancel($owner, CancellationRequest::fromInput($orderId, ['scope' => 'whole']), 'before-success')['refund']['status'])
                ->toBe('awaitingPaymentResolution');
        }
        $gateway->request('POST', '/v1/test/payments/'.$providerId.'/succeed', ['auth_basic' => [
            (string) getenv('GATEWAY_SHOP_ID'), (string) getenv('GATEWAY_SECRET'),
        ]])->getContent();
        $paymentEvent = queuePaymentEvent($db, $container->get(GatewayInbox::class), $orderId, $providerId, 'payment.succeeded');
        $reconcile = $container->get(ReconcileGatewayEvent::class);
        expect($reconcile->handle($paymentEvent, $delivery->claim('payment', $paymentEvent->intentId, 'verify-for-refund', 15)))
            ->toBeNull();
        $places = $db->fetchFirstColumn('SELECT id FROM booking_registration WHERE order_id = ? ORDER BY id', [$orderId]);
        $select = static fn (int $index): CancellationRequest => CancellationRequest::fromInput(
            $orderId, ['scope' => 'selected', 'registrationIds' => [$places[$index]]],
        );
        if (!$compensation) {
            expect($cancel->cancel($owner, $select(0), 'first-partial')['refund']['status'])->toBe('processing');
        }
        $first = refundBackgroundMessage($db, $providerId, $places[0]);
        $worker = static fn (BackgroundMessage $message, string $claimOwner): Process => new Process([
            PHP_BINARY, 'tests/Support/payment-creation-probe.php', $message->intentId, $message->referenceId, $claimOwner, 'refund',
        ], dirname(__DIR__, 2), timeout: 10);
        $providerRefunds = static fn (): array => array_values(array_filter(
            $gateway->request('GET', '/_admin/state')->toArray()['refunds'],
            static fn (array $refund): bool => $providerId === $refund['payment_id'],
        ));
        $gateway->request('PUT', '/_admin/chaos', ['json' => [
            'timeout_rate' => 1, 'timeout_commit_rate' => 1,
        ]])->getContent();
        $firstAttempt = $workers[] = $worker($first, 'loses-first-response');
        $firstAttempt->start();
        $deadline = microtime(true) + 2;
        do {
            $committed = $providerRefunds();
            if ([] !== $committed) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect($committed)->toHaveCount(1)
            ->and($firstAttempt->isRunning())->toBeTrue()
            ->and($db->fetchAssociative('SELECT stage, provider_refund_id, amount_minor FROM payment_refund WHERE id = ?', [$first->referenceId]))
            ->toBe(['stage' => 'started', 'provider_refund_id' => null, 'amount_minor' => $compensation ? 59700 : 19900]);
        expect($db->fetchOne('SELECT count(*) FROM notification_delivery WHERE cause = ?', ['booking-refunded:'.$first->referenceId]))->toBe(0);
        $refundEvent = queueRefundEvent($db, $container->get(GatewayInbox::class), $committed[0]['id'], $providerId,
            $compensation ? '597.00' : '199.00');
        $refundClaim = $delivery->claim('payment', $refundEvent->intentId, 'early-refund-webhook', 15);
        expect($reconcile->handle($refundEvent, $refundClaim))->toBe(DeliveryError::OutcomeUnknown);

        $second = null;
        if (!$compensation) {
            // No financial I/O may hold the event lock while the first request is hanging.
            expect($cancel->cancel($owner, $select(1), 'second-partial')['refund']['status'])->toBe('processing')
                ->and($db->fetchOne('SELECT sum(amount_minor)::bigint FROM payment_refund WHERE provider_payment_id = ?', [$providerId]))->toBe(39800);
            $second = refundBackgroundMessage($db, $providerId, $places[1]);
        }
        expect($firstAttempt->wait())->toBe(0)->and(trim($firstAttempt->getOutput()))->toBe(DeliveryError::OutcomeUnknown->value);
        $gateway->request('PUT', '/_admin/chaos', ['json' => ['timeout_rate' => 0]])->getContent();
        $repeatMessage = $first;
        if ($compensation) {
            $db->executeStatement("UPDATE background_delivery SET lease_expires_at = clock_timestamp() WHERE consumer = 'payment' AND intent_id = ?", [$first->intentId]);
        } else {
            $db->executeStatement(<<<'SQL'
                UPDATE background_delivery SET stage = 'failure_reported', attempts = 6,
                    error_code = 'external_outcome_unknown', lease_owner = NULL, lease_expires_at = NULL
                WHERE consumer = 'payment' AND intent_id = ?
                SQL, [$first->intentId]);
            $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$owner->id]);
            $immutableSql = "SELECT provider_key, encode(request_hash, 'hex') AS request_hash, amount_minor FROM payment_refund WHERE id = ?";
            $original = $db->fetchAssociative($immutableSql, [$first->referenceId]);
            $admin = $container->get(RetryOperation::class);
            $accepted = $admin->accept($owner, $first->referenceId, 'resume-refund', 'retry-request');
            expect($admin->accept($owner, $first->referenceId, 'resume-refund', 'retry-replay'))->toBe($accepted)
                ->and($db->fetchAssociative("SELECT subject, result FROM operations_audit WHERE target_id = ? AND action = 'finance.retry'", [$first->referenceId]))
                ->toBe(['subject' => 'payment.refund', 'result' => 'accepted'])
                ->and($db->fetchAssociative($immutableSql, [$first->referenceId]))->toBe($original)
                ->and($delivery->state('payment', $first->intentId))->toBe(DeliveryState::FailureReported);
            $repeatMessage = new BackgroundMessage($accepted['retryId'], 'payment.refund', 1, $first->referenceId);
        }
        $replay = $workers[] = $worker($repeatMessage, 'replay-first');
        $replay->start();
        if (null !== $second) {
            $another = $workers[] = $worker($second, 'concurrent-second');
            $another->start();
            expect($another->wait())->toBe(0)->and(trim($another->getOutput()))->toBe('completed');
        }
        expect($replay->wait())->toBe(0)->and(trim($replay->getOutput()))->toBe('completed');
        $ledger = $db->fetchAllAssociative('SELECT provider_refund_id, amount_minor, stage FROM payment_refund
            WHERE provider_payment_id = ? ORDER BY provider_refund_id', [$providerId]);
        $remote = $providerRefunds();
        expect($remote)->toHaveCount($compensation ? 1 : 2);
        expect(array_column($remote, 'amount'))->toBe($compensation ? [59700] : [19900, 19900]);
        usort($remote, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        expect($ledger)->toBe(array_map(static fn (array $refund): array => [
            'provider_refund_id' => $refund['id'], 'amount_minor' => $compensation ? 59700 : 19900, 'stage' => 'succeeded',
        ], $remote))->and($db->fetchOne('SELECT provider_refund_id FROM payment_refund WHERE id = ?', [$first->referenceId]))
            ->toBe($committed[0]['id'])
            ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE order_id = ? AND status = 'confirmed'", [$orderId]))
            ->toBe($compensation ? 0 : 1);
        expect($reconcile->handle($refundEvent, $refundClaim))->toBeNull()
            ->and($delivery->state('payment', $refundEvent->intentId))->toBe(DeliveryState::Completed);
        expect($db->fetchAllAssociative('SELECT recipient, locale, subject FROM notification_delivery WHERE cause = ?',
            ['booking-refunded:'.$first->referenceId]))->toBe([[
                'recipient' => 'owner@create-booking.example.test', 'locale' => 'en', 'subject' => 'Your refund is complete',
            ]]);
        $wrongRefund = queueRefundEvent($db, $container->get(GatewayInbox::class), $committed[0]['id'], $providerId, '1.00');
        expect($reconcile->handle($wrongRefund, $delivery->claim('payment', $wrongRefund->intentId, 'wrong-refund-amount', 15)))
            ->toBe(DeliveryError::Permanent)
            ->and($db->fetchAllAssociative('SELECT provider_refund_id, amount_minor, stage FROM payment_refund
                WHERE provider_payment_id = ? ORDER BY provider_refund_id', [$providerId]))->toBe($ledger);
    } finally {
        foreach ($workers as $process) {
            $process->stop();
        }
        $gateway->request('PUT', '/_admin/chaos', ['json' => $chaos])->getContent();
    }
})->with([false, true])->skip('1' !== getenv('API_TEST_PAYMENT_GATEWAY'), 'Requires a dedicated payment gateway with test controls.');

function queueRefundEvent(Connection $db, GatewayInbox $inbox, string $refundId, string $paymentId, string $value): BackgroundMessage
{
    $eventId = $db->fetchOne('SELECT gen_random_uuid()');
    expect($inbox->accept($eventId, 'refund.succeeded', json_encode([
        'id' => $eventId, 'event' => 'refund.succeeded', 'fixture' => 'payment-reconciliation',
        'object' => [
            'id' => $refundId, 'payment_id' => $paymentId, 'status' => 'succeeded',
            'amount' => ['currency' => 'RUB', 'value' => $value],
        ],
    ], JSON_THROW_ON_ERROR)))->toBeTrue();
    $intent = $db->fetchOne("SELECT id FROM background_outbox WHERE message_type = 'payment.gateway_event' AND reference_id = ?", [$eventId]);

    return new BackgroundMessage($intent, 'payment.gateway_event', 1, $eventId);
}

function refundBackgroundMessage(Connection $db, string $providerId, string $registrationId): BackgroundMessage
{
    $row = $db->fetchAssociative(<<<'SQL'
        SELECT outbox.id, refund.id AS refund_id
        FROM payment_refund refund JOIN payment_refund_allocation allocation ON allocation.refund_id = refund.id
        JOIN background_outbox outbox ON outbox.reference_id = refund.id AND outbox.message_type = 'payment.refund'
        WHERE refund.provider_payment_id = ? AND allocation.registration_id = ?
        SQL, [$providerId, $registrationId]);

    return new BackgroundMessage($row['id'], 'payment.refund', 1, $row['refund_id']);
}

it('rejects the whole request without writes on invalid groups or unavailable conditions', function (array $conditions, array $input, string $code): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, $conditions);
    $owner = createBookingOwner($db);

    expect(fn () => self::getContainer()->get(CreateBooking::class)->place($owner, bookingInput($input), 'unaccepted-group'))->toThrow(BookingRejected::class, $code)
        ->and((int) $db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$owner->id]))->toBe(0)
        ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$owner->id]))->toBe(0)
        ->and((int) $db->fetchOne('SELECT count(*) FROM booking_registration WHERE event_id = ?', [Fixture::EVENT]))->toBe(0)
        ->and((int) $db->fetchOne('SELECT count(*) FROM booking_registration_period WHERE event_id = ?', [Fixture::EVENT]))->toBe(0)
        ->and($db->isTransactionActive())->toBeFalse();
})->with([
    'four attendees' => [['priceMinor' => 0], ['participants' => [...bookingInput()['participants'], ['name' => 'Fourth', 'email' => 'fourth@example.test']]], 'VALIDATION_FAILED'],
    'canonical duplicates' => [['priceMinor' => 0], ['participants' => [['name' => 'A', 'email' => 'A@Example.test'], ['name' => 'B', 'email' => 'a@example.test']]], 'VALIDATION_FAILED'],
    'unknown event' => [[], ['eventId' => '00000000-0000-4000-8000-000000000099'], 'EVENT_NOT_FOUND'],
    'hidden event' => [['status' => 'hidden'], [], 'BOOKING_CLOSED'],
    'registration not opened' => [['registrationOpensAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)], [], 'BOOKING_CLOSED'],
    'paid registration already closed' => [['startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 899)], ['confirmedPriceMinor' => 19900], 'BOOKING_CLOSED'],
    'price changed' => [[], [], 'PRICE_CHANGED'],
    'group cannot be paid' => [['priceMinor' => 50000000000], [], 'ORDER_TOTAL_TOO_HIGH'],
    'capacity would split the group' => [['priceMinor' => 0, 'capacity' => 2], [], 'INSUFFICIENT_CAPACITY'],
]);

it('checks the current account and not the principal captured before the transaction', function (string $accountChange, string $code): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);
    $db->executeStatement("UPDATE identity_account SET $accountChange WHERE id = ?", [$owner->id]);

    expect(fn () => self::getContainer()->get(CreateBooking::class)->place($owner, bookingInput(), 'unaccepted-group'))->toThrow(BookingRejected::class, $code)
        ->and((int) $db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$owner->id]))->toBe(0);
})->with([
    'unverified' => ['email_verified_at = NULL', 'EMAIL_VERIFICATION_REQUIRED'],
    'inactive' => ['active = FALSE', 'AUTHENTICATION_REQUIRED'],
    'stale credential version' => ['credential_version = credential_version + 1', 'AUTHENTICATION_REQUIRED'],
]);

function bookingProcess(AccountPrincipal $owner, array $body, string $key, bool $loseResponse = false, array $env = []): Process
{
    return new Process(
        [PHP_BINARY, 'tests/Support/booking-process.php', $owner->id, $key, $loseResponse ? 'lose-response' : 'respond'],
        dirname(__DIR__, 2),
        env: $env,
        input: json_encode($body, JSON_THROW_ON_ERROR),
        timeout: 10,
    );
}

it('persists the exact payment operation before I/O and reuses it after a restart with changed configuration', function (string $locale): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $owner = createBookingOwner($db);
    $body = bookingInput(['confirmedPriceMinor' => 19900, 'locale' => $locale]);
    $first = bookingProcess($owner, $body, 'immutable-payment', env: [
        'PAYMENT_NOTIFICATION_URL' => 'https://api.example.test/webhooks/gateway',
    ]);
    $first->mustRun();
    $acceptance = json_decode(explode("\n", trim($first->getOutput()))[1], true, flags: JSON_THROW_ON_ERROR);
    $orderId = $acceptance['orderId'];
    expect($db->createSchemaManager()->tablesExist(['payment_creation', 'payment_gateway_inbox']))->toBeTrue();
    $select = <<<'SQL'
        SELECT p.id, p.provider_key, convert_from(p.request_bytes, 'UTF8') AS body, encode(p.request_hash, 'hex') AS hash,
            p.amount_minor, p.currency, p.return_url, p.notification_url, o.message_type, o.schema_version
        FROM payment_creation p JOIN background_outbox o ON o.reference_id = p.id
        WHERE p.order_id = ?
        SQL;
    $operation = $db->fetchAssociative($select, [$orderId]);
    $expectedBody = '{"amount":{"value":"597.00","currency":"RUB"},"metadata":{"order_id":"'.$orderId
        .'"},"return_url":"https://eventhub.example.test/'.$locale.'/orders/'.$orderId.'","notification_url":"https://api.example.test/webhooks/gateway"}';
    expect($operation)->toMatchArray([
        'provider_key' => 'eventhub-create-'.$operation['id'],
        'body' => $expectedBody,
        'hash' => hash('sha256', $expectedBody),
        'amount_minor' => 59700,
        'currency' => 'RUB',
        'return_url' => 'https://eventhub.example.test/'.$locale.'/orders/'.$orderId,
        'notification_url' => 'https://api.example.test/webhooks/gateway',
        'message_type' => 'payment.create',
        'schema_version' => 1,
    ])->and(strlen($operation['provider_key']))->toBeLessThanOrEqual(64);

    $retry = bookingProcess($owner, $body, 'immutable-payment', env: [
        'PAYMENT_NOTIFICATION_URL' => 'https://another.example.test/webhooks/gateway',
        'WEB_ORIGIN' => 'https://another-web.example.test',
    ]);
    $retry->mustRun();
    expect(json_decode(explode("\n", trim($retry->getOutput()))[1], true, flags: JSON_THROW_ON_ERROR))->toBe($acceptance)
        ->and($db->fetchAllAssociative($select, [$orderId]))->toBe([$operation]);

    expect(fn () => $db->executeStatement('UPDATE payment_creation SET request_bytes = convert_to(?, \'UTF8\') WHERE id = ?', ['{}', $operation['id']]))
        ->toThrow(DriverException::class);
    expect(fn () => $db->executeStatement(<<<'SQL'
        INSERT INTO payment_creation (order_id, amount_minor, currency, request_bytes, request_hash, return_url, notification_url)
        SELECT order_id, amount_minor, currency, request_bytes, request_hash, return_url, notification_url
        FROM payment_creation WHERE id = ?
        SQL, [$operation['id']]))->toThrow(UniqueConstraintViolationException::class);
})->with(['ru', 'en']);

it('replays a legacy catalog return without rebuilding its gateway bytes or key', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $owner = createBookingOwner($db);
    $orderId = $db->fetchOne(<<<'SQL'
        INSERT INTO booking_order (
            event_id, owner_id, status, currency, unit_price_minor, total_minor, participant_count,
            content_generation, event_starts_at, created_at, hold_expires_at
        ) VALUES (?, ?, 'held', 'RUB', 19900, 19900, 1, 1,
            statement_timestamp() + interval '1 day', statement_timestamp(), statement_timestamp() + interval '900 seconds')
        RETURNING id
        SQL, [Fixture::EVENT, $owner->id]);
    $body = '{"amount":{"value":"199.00","currency":"RUB"},"metadata":{"order_id":"'.$orderId
        .'"},"return_url":"https://eventhub.example.test/en","notification_url":"https://api.example.test/webhooks/gateway"}';
    $id = $db->fetchOne(<<<'SQL'
        INSERT INTO payment_creation (order_id, amount_minor, currency, request_bytes, request_hash, return_url, notification_url, stage)
        VALUES (?, 19900, 'RUB', convert_to(?, 'UTF8'), decode(?, 'hex'),
            'https://eventhub.example.test/en', 'https://api.example.test/webhooks/gateway', 'started')
        RETURNING id
        SQL, [$orderId, $body, hash('sha256', $body)]);
    $db->transactional(fn () => (new Outbox($db))->append('payment-create:'.$id, 'payment.create', 1, $id));
    $message = paymentCreationMessage($db, $orderId);
    $calls = 0;
    $client = new MockHttpClient(function (string $method, string $url, array $options) use ($body, $id, &$calls): MockResponse {
        expect($method)->toBe('POST')
            ->and($options['body'])->toBe($body)
            ->and($options['normalized_headers']['idempotency-key'][0])->toBe('Idempotency-Key: eventhub-create-'.$id);
        ++$calls;

        return new MockResponse('', ['http_code' => 503]);
    }, 'http://payment-gateway:8080');
    $delivery = new Delivery($db);
    $booking = new BookingPayments($db, new EventConditionsProvider($db));
    $service = new CreatePayment($db, $delivery, $booking,
        new GatewayPayments($client, 'fixture-shop', 'fixture-secret', 'https://gateway.example.test'), new RequestStack(),
        new ApplyPaymentState($db, $booking, $delivery, new PaymentRefundIntent($db, new Outbox($db)), bookingNotices($db)));
    $claim = $delivery->claim('payment', $message->intentId, 'legacy-return', 30);
    expect($service->handle($message, $claim))->toBe(DeliveryError::OutcomeUnknown)
        ->and($service->handle($message, $claim))->toBe(DeliveryError::OutcomeUnknown)
        ->and($calls)->toBe(2)
        ->and($db->fetchOne('SELECT return_url FROM payment_creation WHERE id = ?', [$id]))->toBe('https://eventhub.example.test/en');
});

it('cannot commit a paid hold without its payment intention and retries the same key after failure', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $owner = createBookingOwner($db);
    $body = bookingInput(['confirmedPriceMinor' => 19900]);
    $service = self::getContainer()->get(CreateBooking::class);

    $db->executeStatement("ALTER TABLE background_outbox ADD CONSTRAINT booking_test_payment_outbox CHECK (message_type <> 'payment.create')");
    try {
        expect(fn () => $service->place($owner, $body, 'payment-atomic'))->toThrow(DriverException::class)
            ->and($db->fetchOne('SELECT COUNT(*) FROM booking_order WHERE owner_id = ?', [$owner->id]))->toBe(0)
            ->and($db->fetchOne('SELECT COUNT(*) FROM command_receipt WHERE actor_id = ?', [$owner->id]))->toBe(0)
            ->and($db->fetchOne('SELECT COUNT(*) FROM booking_registration WHERE event_id = ?', [Fixture::EVENT]))->toBe(0)
            ->and($db->fetchOne('SELECT COUNT(*) FROM booking_registration_period WHERE event_id = ?', [Fixture::EVENT]))->toBe(0)
            ->and($db->fetchOne('SELECT COUNT(*) FROM payment_creation'))->toBe(0);
    } finally {
        $db->executeStatement('ALTER TABLE background_outbox DROP CONSTRAINT booking_test_payment_outbox');
    }
    expect($service->place($owner, $body, 'payment-atomic')['state']['status'])->toBe('held');
});

it('recovers the original paid acceptance after a process drops the response following commit', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $owner = createBookingOwner($db);
    $body = bookingInput(['confirmedPriceMinor' => 19900]);
    $process = bookingProcess($owner, $body, 'lost-response', true);

    expect($process->run())->toBe(17)
        ->and(trim($process->getOutput()))->toMatch('/\A\d+\ncommitted\z/');
    $accepted = $db->fetchAssociative(<<<'SQL'
        SELECT o.id, o.created_at, o.hold_expires_at
        FROM booking_order o JOIN command_receipt r ON r.result_id = o.id AND r.actor_id = o.owner_id
        WHERE r.actor_id = ? AND r.idempotency_key = 'lost-response' AND r.result_status = 201
        SQL, [$owner->id]);
    expect($accepted)->toBeArray();

    applyBookingConditions($db, ['priceMinor' => 27000, 'status' => 'hidden']);
    // Model a later payment result independently of the create command.
    $db->executeStatement("UPDATE booking_order SET status = 'confirmed', confirmed_at = statement_timestamp() WHERE id = ?", [$accepted['id']]);
    $db->executeStatement("UPDATE booking_registration SET status = 'confirmed', confirmed_at = statement_timestamp() WHERE order_id = ?", [$accepted['id']]);
    $replay = self::getContainer()->get(CreateBooking::class)->place($owner, $body, 'lost-response');
    $utc = new DateTimeZone('UTC');
    $wireTime = static fn (string $value): string => (new DateTimeImmutable($value))->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z');
    expect($replay)->toBe([
        'orderId' => $accepted['id'],
        'eventId' => Fixture::EVENT,
        'createdAt' => $wireTime($accepted['created_at']),
        'serverNow' => $wireTime($accepted['created_at']),
        'state' => ['status' => 'held', 'holdExpiresAt' => $wireTime($accepted['hold_expires_at'])],
        'price' => ['unitPriceMinor' => 19900, 'totalMinor' => 59700, 'currency' => 'RUB'],
    ])->and($db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$owner->id]))->toBe(1)
        ->and($db->fetchOne('SELECT count(*) FROM booking_registration WHERE order_id = ?', [$accepted['id']]))->toBe(3)
        ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$owner->id]))->toBe(1);
});

it('compares normalized intent under the original key and does not accept changed participants', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);
    $service = self::getContainer()->get(CreateBooking::class);
    $body = bookingInput();
    $original = $service->place($owner, $body, 'one-intent');

    $normalized = array_reverse($body, true);
    $normalized['participants'][0] = ['email' => ' Pat@BOOKING.example.TEST ', 'name' => 'Pat'];
    expect($service->place($owner, $normalized, 'one-intent'))->toBe($original);

    $body['participants'][1]['email'] = 'different@example.test';
    expect(fn () => $service->place($owner, $body, 'one-intent'))->toThrow(BookingRejected::class, 'IDEMPOTENCY_KEY_REUSED')
        ->and($service->place($owner, $normalized, 'one-intent'))->toBe($original)
        ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$owner->id]))->toBe(1)
        ->and($db->fetchOne('SELECT count(*) FROM booking_registration WHERE order_id = ?', [$original['orderId']]))->toBe(3);
});

function runBookingRace(Connection $db, array $processes): array
{
    try {
        (new EventConditionsProvider($db))->withLocked(Fixture::EVENT, static function () use ($db, $processes): void {
            foreach ($processes as $process) {
                $process->start();
            }
            foreach ($processes as $process) {
                expect($process->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, "\n")))->toBeTrue();
            }
            [$first, $second] = array_map(static fn (Process $process): int => (int) trim($process->getOutput()), $processes);
            $deadline = microtime(true) + 0.45;
            do {
                $waiting = $db->fetchOne('SELECT count(DISTINCT pid) FROM pg_locks WHERE pid IN (?, ?) AND NOT granted', [$first, $second]);
                if (2 === $waiting) {
                    break;
                }
                usleep(5000);
            } while (microtime(true) < $deadline);
            expect($waiting)->toBe(2);
        });

        $results = [];
        foreach ($processes as $process) {
            expect($process->wait())->toBe(0);
            $results[] = json_decode(explode("\n", trim($process->getOutput()), 2)[1], true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    } finally {
        foreach ($processes as $process) {
            $process->stop();
        }
    }
}

it('returns one acceptance to two concurrent connections using the same key', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);
    $body = bookingInput();
    $results = runBookingRace($db, [bookingProcess($owner, $body, 'same-key'), bookingProcess($owner, $body, 'same-key')]);

    expect($results[0])->toBe($results[1])
        ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$owner->id]))->toBe(1)
        ->and($db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$owner->id]))->toBe(1)
        ->and($db->fetchOne('SELECT count(*) FROM booking_registration WHERE order_id = ?', [$results[0]['orderId']]))->toBe(3);
});

it('accepts exactly one complete group under an actual PostgreSQL race without exposing the other owner', function (int $capacity, string $email, string $expectedCode): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, ['priceMinor' => 0, 'capacity' => $capacity]);
    $first = createBookingOwner($db);
    $second = createBookingOwner($db, 'second');
    $results = runBookingRace($db, [
        bookingProcess($first, bookingInput(['participants' => [
            ['name' => 'Pat', 'email' => 'Pat@booking.example.test'],
            ['name' => 'First only', 'email' => 'first-only@example.test'],
        ]]), 'competing-group'),
        bookingProcess($second, bookingInput(['participants' => [
            ['name' => 'Shared or distinct', 'email' => $email],
            ['name' => 'Second only', 'email' => 'second-only@example.test'],
        ]]), 'competing-group'),
    ]);
    $winner = isset($results[0]['orderId']) ? $results[0] : $results[1];
    $loser = isset($results[0]['orderId']) ? $results[1] : $results[0];

    expect($loser)->toBe(['code' => $expectedCode])
        ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id IN (?, ?)', [$first->id, $second->id]))->toBe(1)
        ->and($db->fetchOne('SELECT count(*) FROM booking_order WHERE event_id = ?', [Fixture::EVENT]))->toBe(1)
        ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE event_id = ? AND order_id = ? AND status = 'confirmed'", [Fixture::EVENT, $winner['orderId']]))->toBe(2)
        ->and($db->fetchOne('SELECT count(*) FROM booking_registration_period WHERE event_id = ? AND end_generation IS NULL', [Fixture::EVENT]))->toBe(2);
})->with([
    'last two seats' => [2, 'other@example.test', 'INSUFFICIENT_CAPACITY'],
    'same canonical email' => [4, 'pAT@BOOKING.example.test', 'ATTENDEE_ALREADY_REGISTERED'],
]);

it('serializes actual Booking writes and snapshot applies under either lock order', function (bool $applyFirst, string $change, string $rejection): void {
    $db = self::getContainer()->get(Connection::class);
    expect(ContentHandoffFixture::apply($db))->toBe('applied');
    $owner = createBookingOwner($db);
    $service = self::getContainer()->get(CreateBooking::class);
    $oldInput = bookingInput(['confirmedPriceMinor' => 19900]);
    $old = $service->place($owner, $oldInput, 'race-original');
    $input = bookingInput(['confirmedPriceMinor' => 19900, 'participants' => [
        ['name' => 'New colleague', 'email' => 'snapshot-race@example.test'],
    ]]);
    $key = 'snapshot-race';

    $report = BookingSnapshotRace::run($db, $owner->id, Fixture::EVENT, ContentHandoffFixture::SECOND_EVENT,
        $applyFirst, $input, $key, 'fixture-'.$change);

    expect($report['sync'])->toBe('applied')
        ->and($db->fetchOne('SELECT generation FROM content_sync_state WHERE id=1'))->toBe(2)
        ->and($service->place($owner, $oldInput, 'race-original'))->toBe($old);
    if ($applyFirst) {
        expect($report['booking'])->toBe(['code' => $rejection]);
    } else {
        expect($report['booking']['state']['status'])->toBe('held')
            ->and($report['booking']['price'])->toBe(['unitPriceMinor' => 19900, 'totalMinor' => 19900, 'currency' => 'RUB'])
            ->and($service->place($owner, $input, $key))->toBe($report['booking']);
    }
    $newInput = array_replace($input, ['participants' => [['name' => 'Later', 'email' => 'after-snapshot@example.test']]]);
    expect(fn () => $service->place($owner, $newInput, 'after-snapshot'))->toThrow(BookingRejected::class, $rejection)
        ->and($db->fetchOne("SELECT count(*) FROM command_receipt WHERE actor_id=? AND operation='booking.create'", [$owner->id]))->toBe($applyFirst ? 1 : 2)
        ->and($db->fetchOne('SELECT used FROM booking_active_occupancy WHERE event_id=?', [Fixture::EVENT]))->toBe($applyFirst ? 3 : 4)
        ->and($db->fetchAllAssociative(<<<'SQL'
            SELECT o.content_generation, o.unit_price_minor, p.start_generation, p.end_generation, count(*) AS seats
            FROM booking_registration r
            JOIN booking_order o ON o.id=r.order_id
            JOIN booking_registration_period p ON p.registration_id=r.id
            WHERE r.event_id=? AND r.status='held'
            GROUP BY o.content_generation,o.unit_price_minor,p.start_generation,p.end_generation
            SQL, [Fixture::EVENT]))->toBe([
            ['content_generation' => 1, 'unit_price_minor' => 19900, 'start_generation' => 1, 'end_generation' => null, 'seats' => $applyFirst ? 3 : 4],
        ]);
})->with([
    'price/apply first' => [true, 'price', 'PRICE_CHANGED'],
    'price/booking first' => [false, 'price', 'PRICE_CHANGED'],
    'publication/apply first' => [true, 'publication', 'BOOKING_CLOSED'],
    'publication/booking first' => [false, 'publication', 'BOOKING_CLOSED'],
    'capacity/apply first' => [true, 'capacity', 'INSUFFICIENT_CAPACITY'],
    'capacity/booking first' => [false, 'capacity', 'INSUFFICIENT_CAPACITY'],
]);

it('fails a bounded event lock wait without consuming the key or changing an active group', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);
    $service = self::getContainer()->get(CreateBooking::class);
    $placed = $service->place($owner, bookingInput(), 'already-confirmed');
    $holder = DriverManager::getConnection($db->getParams());
    $input = bookingInput(['participants' => [['name' => 'New colleague', 'email' => 'fresh@example.test']]]);
    try {
        (new EventConditionsProvider($holder))->withLocked(Fixture::EVENT, static function () use ($db, $service, $owner, $input, $placed): void {
            $started = microtime(true);
            expect(fn () => $service->place($owner, $input, 'blocked-event'))->toThrow(BookingRejected::class, 'BOOKING_UNAVAILABLE')
                ->and(microtime(true) - $started)->toBeLessThan(3.0)
                ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$owner->id]))->toBe(1)
                ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE order_id = ? AND status = 'confirmed'", [$placed['orderId']]))->toBe(3);
        });
    } finally {
        $holder->close();
    }
    expect($service->place($owner, $input, 'blocked-event')['state'])->toBe(['status' => 'confirmed']);
});

it('recognizes the active owner and only a currently verified matching attendee', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);
    $body = bookingInput(['participants' => [['name' => 'Colleague', 'email' => 'COLLEAGUE@create-booking.example.test']]]);
    $order = self::getContainer()->get(CreateBooking::class)->place($owner, $body, 'access-free');
    $access = new BookingAccess($db, new AccountAccess($db, new NativePasswordHasher()));
    $now = new DateTimeImmutable();
    applyBookingConditions($db, ['priceMinor' => 0, 'status' => 'hidden']);

    expect($access->eventAccess(Fixture::EVENT, $owner, $now))->toBe(['owner' => true, 'attendee' => false]);
    $colleague = createBookingOwner($db, 'colleague', false);
    expect($access->eventAccess(Fixture::EVENT, $colleague, $now))->toBe(['owner' => false, 'attendee' => false]);
    $db->executeStatement('UPDATE identity_account SET email_verified_at = statement_timestamp() WHERE id = ?', [$colleague->id]);
    expect($access->eventAccess(Fixture::EVENT, $colleague, $now))->toBe(['owner' => false, 'attendee' => true])
        ->and($access->occupiedSeats([Fixture::EVENT, Fixture::VENUE]))->toBe([Fixture::EVENT => 1, Fixture::VENUE => 0]);
    $db->executeStatement('UPDATE identity_account SET credential_version = credential_version + 1 WHERE id = ?', [$colleague->id]);
    expect($access->eventAccess(Fixture::EVENT, $colleague, $now))->toBe(['owner' => false, 'attendee' => false]);
    expect($db->fetchOne('SELECT count(*) FROM booking_registration WHERE order_id = ?', [$order['orderId']]))->toBe(1);
});

it('ends held access at the exact deadline without counting the seat as released early', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $owner = createBookingOwner($db);
    $colleague = createBookingOwner($db, 'colleague');
    $body = bookingInput(['confirmedPriceMinor' => 19900, 'participants' => [['name' => 'Colleague', 'email' => 'colleague@create-booking.example.test']]]);
    $order = self::getContainer()->get(CreateBooking::class)->place($owner, $body, 'access-paid');
    $access = new BookingAccess($db, new AccountAccess($db, new NativePasswordHasher()));
    $deadline = new DateTimeImmutable($order['state']['holdExpiresAt']);

    expect($access->eventAccess(Fixture::EVENT, $owner, $deadline->modify('-1 microsecond')))->toBe(['owner' => true, 'attendee' => false])
        ->and($access->eventAccess(Fixture::EVENT, $colleague, $deadline->modify('-1 microsecond')))->toBe(['owner' => false, 'attendee' => true])
        ->and($access->eventAccess(Fixture::EVENT, $owner, $deadline))->toBe(['owner' => false, 'attendee' => false])
        ->and($access->eventAccess(Fixture::EVENT, $colleague, $deadline))->toBe(['owner' => false, 'attendee' => false])
        ->and($access->occupiedSeats([Fixture::EVENT]))->toBe([Fixture::EVENT => 1]);
});

it('queues one localized free confirmation per address and delivers it to a colleague without an account', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);
    $known = createBookingOwner($db, 'known');
    $db->executeStatement("UPDATE identity_account SET locale = 'ru' WHERE id = ?", [$known->id]);
    $guestEmail = 'free-'.bin2hex(random_bytes(8)).'@booking.example.test';
    $body = bookingInput(['locale' => 'en', 'participants' => [
        ['name' => 'Guest', 'email' => $guestEmail, 'locale' => 'ru'],
        ['name' => 'Known', 'email' => 'KNOWN@create-booking.example.test', 'locale' => 'en'],
        ['name' => 'Owner', 'email' => 'OWNER@create-booking.example.test', 'locale' => 'ru'],
    ]]);
    $service = self::getContainer()->get(CreateBooking::class);
    $accepted = $service->place($owner, $body, 'free-confirmation');
    expect($service->place($owner, $body, 'free-confirmation'))->toBe($accepted);
    $rows = $db->fetchAllAssociative(<<<'SQL'
        SELECT n.id, n.recipient, n.locale, n.subject, n.body, n.stage, o.id AS intent_id
        FROM notification_delivery n JOIN background_outbox o ON o.reference_id = n.id
        WHERE n.cause = ? AND n.kind = 'booking.confirmed' AND o.message_type = 'notification.send'
        ORDER BY n.recipient
        SQL, ['booking-confirmed:'.$accepted['orderId']]);
    $rows = array_column($rows, null, 'recipient');
    expect($rows)->toHaveCount(3)
        ->and($rows['owner@create-booking.example.test']['locale'])->toBe('en')
        ->and($rows['owner@create-booking.example.test']['body'])->toContain('Title', $accepted['orderId'])->not->toContain($guestEmail)
        ->and($rows['KNOWN@create-booking.example.test']['locale'])->toBe('ru')
        ->and($rows[$guestEmail]['locale'])->toBe('ru')
        ->and($rows[$guestEmail]['subject'])->toBe('Запись на мероприятие подтверждена')
        ->and($rows[$guestEmail]['body'])->toContain('Название', $accepted['orderId'])
        ->and($rows[$guestEmail]['stage'])->toBe('pending')
        ->and($db->fetchOne('SELECT count(*) FROM identity_account WHERE email_key = ?', [$guestEmail]))->toBe(0);

    $guest = $rows[$guestEmail];
    $delivery = new Delivery($db);
    $claim = $delivery->claim('notification', $guest['intent_id'], 'booking-confirmation-test', 60);
    expect($claim)->not->toBeNull();
    $sender = self::getContainer()->get(NotificationSender::class);
    expect($sender->send(new BackgroundMessage($guest['intent_id'], 'notification.send', 1, $guest['id']), $claim))->toBeNull()
        ->and($db->fetchOne('SELECT stage FROM notification_delivery WHERE id = ?', [$guest['id']]))->toBe('sent');
    $mailpit = HttpClient::create(['timeout' => 3, 'max_duration' => 5]);
    $messages = $mailpit->request('GET', 'http://mailpit:8025/api/v1/messages')->toArray()['messages'];
    $matching = array_values(array_filter($messages, static fn (array $message): bool => [$guestEmail] === array_column($message['To'], 'Address')));
    expect($matching)->toHaveCount(1);
    $mail = $mailpit->request('GET', 'http://mailpit:8025/api/v1/message/'.$matching[0]['ID'])->toArray();
    expect($mail['Subject'])->toBe('Запись на мероприятие подтверждена')
        ->and($mail['Text'])->toContain('Название', $accepted['orderId']);
});

it('does not queue a free confirmation for a paid hold', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db);
    $result = self::getContainer()->get(CreateBooking::class)->place(createBookingOwner($db), bookingInput(['confirmedPriceMinor' => 19900]), 'paid-not-confirmed');
    expect($result['state']['status'])->toBe('held')
        ->and($db->fetchOne('SELECT count(*) FROM notification_delivery WHERE cause = ?', ['booking-confirmed:'.$result['orderId']]))->toBe(0);
});

it('does not keep the receipt or seats when the shared commit is rejected', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);
    $service = self::getContainer()->get(CreateBooking::class);

    $db->executeStatement('ALTER TABLE command_receipt ADD CONSTRAINT booking_test_receipt_fk FOREIGN KEY (result_id)
        REFERENCES booking_registration (id) DEFERRABLE INITIALLY DEFERRED NOT VALID');
    try {
        expect(fn () => $service->place($owner, bookingInput(), 'rollback-receipt'))->toThrow(ForeignKeyConstraintViolationException::class, 'booking_test_receipt_fk')
            ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$owner->id]))->toBe(0)
            ->and($db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$owner->id]))->toBe(0)
            ->and($db->fetchOne('SELECT count(*) FROM booking_registration WHERE event_id = ?', [Fixture::EVENT]))->toBe(0)
            ->and($db->fetchOne('SELECT count(*) FROM booking_registration_period WHERE event_id = ?', [Fixture::EVENT]))->toBe(0);
    } finally {
        $db->executeStatement('ALTER TABLE command_receipt DROP CONSTRAINT booking_test_receipt_fk');
    }
    expect($service->place($owner, bookingInput(), 'rollback-receipt')['state'])->toBe(['status' => 'confirmed']);
});

it('returns a retryable conflict on a blocked receipt claim without accepting a second command', function (): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);
    $service = self::getContainer()->get(CreateBooking::class);
    $holder = DriverManager::getConnection($db->getParams());
    $holder->beginTransaction();
    try {
        $holder->executeStatement('LOCK TABLE public.command_receipt IN SHARE MODE');
        expect(fn () => $service->place($owner, bookingInput(), 'blocked-claim'))->toThrow(BookingRejected::class, 'COMMAND_IN_PROGRESS')
            ->and($db->isTransactionActive())->toBeFalse()
            ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$owner->id]))->toBe(0)
            ->and($db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$owner->id]))->toBe(0);
    } finally {
        $holder->rollBack();
        $holder->close();
    }
    expect($service->place($owner, bookingInput(), 'blocked-claim')['state'])->toBe(['status' => 'confirmed']);
});

it('rejects an invalid key before accepting the command', function (string $key): void {
    $db = self::getContainer()->get(Connection::class);
    applyBookingConditions($db, ['priceMinor' => 0]);
    $owner = createBookingOwner($db);

    expect(fn () => self::getContainer()->get(CreateBooking::class)->place($owner, bookingInput(), $key))->toThrow(BookingRejected::class, 'INVALID_IDEMPOTENCY_KEY')
        ->and($db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$owner->id]))->toBe(0);
})->with(['', 'with spaces', "newline\n", str_repeat('x', 129)]);
