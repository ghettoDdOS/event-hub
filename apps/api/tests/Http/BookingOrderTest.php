<?php

declare(strict_types=1);

use App\Integration\Messaging\BackgroundAmqp;
use App\Integration\Messaging\PublishOutcome;
use App\Module\Background\DTO\OutboxClaim;
use App\Module\Booking\Service\BookingPayments;
use App\Module\Booking\Service\ScheduleBookingExpiry;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Tests\Support\BackgroundProbe;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;
use Symfony\Component\HttpKernel\HttpCache\Store;
use Symfony\Component\Process\Process;

function bookingHttpRequest(KernelBrowser $client, string $path, string $csrf, string $body, array $headers = []): Response
{
    $client->request('POST', 'https://api.eventhub.example.test/api/'.$path, server: $headers + [
        'HTTP_ORIGIN' => 'https://eventhub.example.test',
        'HTTP_X_CSRF_TOKEN' => $csrf,
        'CONTENT_TYPE' => 'application/json',
    ], content: $body);

    return $client->getResponse();
}

function bookingHttpCsrf(KernelBrowser $client): string
{
    $client->request('GET', 'https://api.eventhub.example.test/api/csrf');

    return json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
}

function bookingHttpLogin(KernelBrowser $client, string $password, string $email = 'owner@booking-http.example.test'): string
{
    $response = bookingHttpRequest($client, 'identity/session', bookingHttpCsrf($client),
        json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR));
    expect($response->getStatusCode())->toBe(200);

    return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['csrf']['token'];
}

function seedBookingHttp(Connection $db, bool $verified, int $startAfter = 7200): string
{
    $items = Fixture::items();
    $items[2]['startsAt'] = gmdate('Y-m-d\TH:i:s\Z', time() + $startAfter);
    $items[2]['registrationOpensAt'] = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'test-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
    $id = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        VALUES ('owner@booking-http.example.test', 'owner@booking-http.example.test', 'Owner', ?, 'en',
            CASE WHEN ? THEN statement_timestamp() END) RETURNING id
        SQL, [password_hash('original fixture password', PASSWORD_ARGON2ID), $verified ? 'true' : 'false']);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'participant')", [$id]);

    return $id;
}

function bookingHttpBody(int $price = 19900): string
{
    return json_encode([
        'eventId' => Fixture::EVENT,
        'confirmedPriceMinor' => $price,
        'participants' => [['name' => 'Colleague', 'email' => 'colleague@booking-http.example.test']],
    ], JSON_THROW_ON_ERROR);
}

it('rechecks a live organizer assignment before returning participants on every request', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    $id = seedBookingHttp($db, true);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'organizer')", [$id]);
    $items = Fixture::items();
    $items[2]['organizerIds'] = [$id];
    $items[2]['startsAt'] = gmdate('Y-m-d\TH:i:s\Z', time() + 7200);
    $items[2]['registrationOpensAt'] = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'test-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');

    $key = 'fixture-private-cms-assignment-read-key';
    $oldEnv = $_ENV['CMS_READ_KEY'] ?? null;
    $oldServer = $_SERVER['CMS_READ_KEY'] ?? null;
    $_ENV['CMS_READ_KEY'] = $_SERVER['CMS_READ_KEY'] = $key;
    try {
        $status = 200;
        $response = ['eventId' => Fixture::EVENT, 'organizerIds' => ['Opaque/Organizer-X', $id], 'checkedAt' => '2026-11-24T12:00:00Z'];
        $padding = '';
        $cms = new MockHttpClient(static function (string $method, string $url, array $options) use ($key, &$status, &$response, &$padding): MockResponse {
            expect($method)->toBe('GET')
                ->and($url)->toBe('https://cms.example.test/internal/content/v1/events/'.Fixture::EVENT.'/organizers')
                ->and($options['headers'])->toContain('Authorization: Bearer '.$key)
                ->and($options['max_redirects'])->toBe(0)
                ->and($options['max_duration'])->toBe(2.0);

            return new MockResponse($padding.json_encode($response, JSON_THROW_ON_ERROR), [
                'http_code' => $status,
                'response_headers' => ['content-type: application/json', 'cache-control: no-store'],
            ]);
        });
        self::getContainer()->set('test.cms.client', $cms);
        $csrf = bookingHttpLogin($client, 'original fixture password');
        expect(bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), ['HTTP_IDEMPOTENCY_KEY' => 'assignment-order'])
            ->getStatusCode())->toBe(201);
        $read = static function () use ($client): Response {
            $client->request('GET', 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants');

            return $client->getResponse();
        };

        $result = $read();
        expect($result->getStatusCode())->toBe(200)
            ->and($result->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and(json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'][0]['email'])
            ->toBe('colleague@booking-http.example.test');
        $response['organizerIds'] = ['Opaque/Organizer-X', strtoupper($id)];
        $denied = $read();
        expect($denied->getStatusCode())->toBe(403)
            ->and($denied->getContent())->not->toContain('colleague@booking-http.example.test');

        $response['organizerIds'] = [$id];
        $response['eventId'] = '00000000-0000-4000-8000-000000000099';
        expect($read()->getStatusCode())->toBe(503);
        $response['eventId'] = Fixture::EVENT;
        $response['organizerIds'] = [$id, 'not a valid ID'];
        expect($read()->getStatusCode())->toBe(503);
        $response['organizerIds'] = [$id];
        $padding = str_repeat(' ', 32768);
        expect($read()->getStatusCode())->toBe(503);
        $padding = '';
        foreach ([302, 401] as $upstreamFailure) {
            $status = $upstreamFailure;
            expect($read()->getStatusCode())->toBe(503);
        }
        $status = 503;
        $failed = $read();
        expect($failed->getStatusCode())->toBe(503)
            ->and(json_decode($failed->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('CMS_ASSIGNMENT_UNAVAILABLE');

        $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$id]);
        $requests = $cms->getRequestsCount();
        expect($read()->getStatusCode())->toBe(200)
            ->and($cms->getRequestsCount())->toBe($requests);
        $db->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role IN ('organizer', 'admin')", [$id]);
        expect($read()->getStatusCode())->toBe(403)
            ->and($cms->getRequestsCount())->toBe($requests);
    } finally {
        unset($_ENV['CMS_READ_KEY'], $_SERVER['CMS_READ_KEY']);
        if (null !== $oldEnv) {
            $_ENV['CMS_READ_KEY'] = $oldEnv;
        }
        if (null !== $oldServer) {
            $_SERVER['CMS_READ_KEY'] = $oldServer;
        }
    }
});

it('pages live workspace assignments and does not let a cursor retain or transfer access', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    $id = seedBookingHttp($db, true);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'organizer')", [$id]);
    $other = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        SELECT 'colleague@booking-http.example.test', 'colleague@booking-http.example.test', 'Other', password_hash, 'en', statement_timestamp()
            FROM identity_account WHERE id = ? RETURNING id
        SQL, [$id]);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'organizer')", [$other]);
    $hidden = 'f0000000-0000-4000-8000-000000000001';
    $archived = 'f0000000-0000-4000-8000-000000000002';
    $unknown = 'f0000000-0000-4000-8000-000000000003';
    $items = Fixture::items();
    $items[] = array_replace($items[2], ['id' => $hidden, 'status' => 'hidden', 'organizerIds' => [$id]]);
    $items[] = array_replace($items[2], ['id' => $archived, 'status' => 'archived']);
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'test-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');

    $key = 'fixture-private-cms-assignment-read-key';
    $oldEnv = $_ENV['CMS_READ_KEY'] ?? null;
    $oldServer = $_SERVER['CMS_READ_KEY'] ?? null;
    $_ENV['CMS_READ_KEY'] = $_SERVER['CMS_READ_KEY'] = $key;
    $live = [Fixture::EVENT, $hidden, $archived, $unknown];
    $failure = false;
    try {
        $cms = new MockHttpClient(static function (string $method, string $url, array $options) use ($id, $key, &$live, &$failure): MockResponse {
            expect($method)->toBe('GET')
                ->and($url)->toStartWith('https://cms.example.test/internal/content/v1/organizers/'.$id.'/events?')
                ->and($options['headers'])->toContain('Authorization: Bearer '.$key);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $size = (int) $query['pageSize'];
            $remaining = array_values(array_filter($live, static fn (string $uuid): bool => strcmp($uuid, $query['afterEventId'] ?? '') > 0));
            $body = ['eventIds' => array_slice($remaining, 0, $size), 'nextCursor' => count($remaining) > $size ? $remaining[$size - 1] : null];

            return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), [
                'http_code' => $failure ? 503 : 200,
                'response_headers' => ['content-type: application/json'],
            ]);
        });
        self::getContainer()->set('test.cms.client', $cms);
        $read = static function (string $query = '') use ($client): Response {
            $client->request('GET', 'https://api.eventhub.example.test/api/workspace/events?locale=en&pageSize=1'.$query);

            return $client->getResponse();
        };
        expect($read()->getStatusCode())->toBe(401);
        bookingHttpLogin($client, 'original fixture password');
        $result = $read();
        expect($result->getStatusCode())->toBe(200)
            ->and($result->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($result->headers->get('X-Robots-Tag'))->toBe('noindex');
        $page = json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR);
        expect(array_column($page['items'], 'eventId'))->toBe([Fixture::EVENT])
            ->and($page['nextCursor'])->toBeString();
        $cursor = '&cursor='.rawurlencode($page['nextCursor']);
        $result = $read($cursor);
        expect($result->getStatusCode())->toBe(200)
            ->and(json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'][0])
            ->toMatchArray(['eventId' => $hidden, 'status' => 'hidden', 'title' => 'Title']);
        $live = [Fixture::EVENT, $archived, $unknown];
        $result = $read($cursor);
        expect($result->getStatusCode())->toBe(200);
        $page = json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR);
        expect(array_column($page['items'], 'eventId'))->toBe([$archived])
            ->and($page['items'][0]['status'])->toBe('archived');
        $sparse = $read('&cursor='.rawurlencode($page['nextCursor']));
        expect(json_decode($sparse->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe(['items' => [], 'nextCursor' => null]);

        bookingHttpLogin($client, 'original fixture password', 'colleague@booking-http.example.test');
        $requests = $cms->getRequestsCount();
        expect($read($cursor)->getStatusCode())->toBe(400)
            ->and($cms->getRequestsCount())->toBe($requests);
        bookingHttpLogin($client, 'original fixture password');
        $failure = true;
        $unavailable = $read($cursor);
        expect($unavailable->getStatusCode())->toBe(503)
            ->and(json_decode($unavailable->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('CMS_ASSIGNMENT_UNAVAILABLE')
            ->and($unavailable->getContent())->not->toContain($archived);
        $db->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role = 'organizer'", [$id]);
        $requests = $cms->getRequestsCount();
        expect($read($cursor)->getStatusCode())->toBe(403);
        $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$id]);
        $result = $read();
        expect($result->getStatusCode())->toBe(200);
        $page = json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $result = $read('&cursor='.rawurlencode($page['nextCursor']));
        $page = json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR);
        expect($page['items'][0])->toMatchArray(['eventId' => $hidden, 'status' => 'hidden']);
        $result = $read('&cursor='.rawurlencode($page['nextCursor']));
        $page = json_decode($result->getContent(), true, flags: JSON_THROW_ON_ERROR);
        expect($page['items'][0])->toMatchArray(['eventId' => $archived, 'status' => 'archived'])
            ->and($page['nextCursor'])->toBeNull()
            ->and($cms->getRequestsCount())->toBe($requests);
    } finally {
        if (null === $oldEnv) {
            unset($_ENV['CMS_READ_KEY']);
        } else {
            $_ENV['CMS_READ_KEY'] = $oldEnv;
        }
        if (null === $oldServer) {
            unset($_SERVER['CMS_READ_KEY']);
        } else {
            $_SERVER['CMS_READ_KEY'] = $oldServer;
        }
    }
});

it('lists only the requested event for a current admin and reports capacity independently of the page filter', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $id = seedBookingHttp($db, true);
    $url = 'https://api.eventhub.example.test/api/events/';
    $path = $url.Fixture::EVENT.'/participants';
    $read = static function (string $uri) use ($client): Response {
        $client->request('GET', $uri);

        return $client->getResponse();
    };
    expect($read($path)->getStatusCode())->toBe(401);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    expect($read($path)->getStatusCode())->toBe(403);

    foreach (['first', 'second'] as $key) {
        $response = bookingHttpRequest($client, 'orders', $csrf,
            str_replace('colleague@', $key.'@', bookingHttpBody()), ['HTTP_IDEMPOTENCY_KEY' => $key]);
        expect($response->getStatusCode())->toBe(201);
    }
    $items = Fixture::items();
    $items[2]['capacity'] = 1;
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'test-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$id]);

    $response = $read($path.'?status=held&pageSize=1');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
    $first = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($first)->toMatchArray(['eventId' => Fixture::EVENT, 'capacity' => 1, 'occupied' => 2, 'overCapacity' => true])
        ->and($first['items'])->toHaveCount(1)
        ->and(array_keys($first['items'][0]))->toBe(['registrationId', 'name', 'email', 'createdAt', 'status'])
        ->and($first['items'][0]['status'])->toBe('held')
        ->and($first['nextCursor'])->toBeString();
    $cursor = $first['nextCursor'];
    $response = $read($path.'?status=held&pageSize=1&cursor='.$cursor);
    expect($response->getStatusCode())->toBe(200);
    $second = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($second['items'])->toHaveCount(1)
        ->and($second['items'][0]['registrationId'])->not->toBe($first['items'][0]['registrationId'])
        ->and($second['nextCursor'])->toBeNull();

    $response = $read($path.'?status=cancelled&pageSize=1');
    expect($response->getStatusCode())->toBe(200)
        ->and(json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR))
        ->toMatchArray(['occupied' => 2, 'items' => [], 'nextCursor' => null]);
    expect($read($path.'?status=cancelled&pageSize=1&cursor='.$cursor)->getStatusCode())->toBe(400)
        ->and($read($path.'?status[]=held')->getStatusCode())->toBe(400)
        ->and($read($url.'00000000-0000-4000-8000-000000000099/participants?status=held&pageSize=1&cursor='.$cursor)->getStatusCode())->toBe(400)
        ->and($read($url.'00000000-0000-4000-8000-000000000099/participants')->getStatusCode())->toBe(404);

    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role = 'admin'", [$id]);
    expect($read($path.'?status=held&pageSize=1&cursor='.$cursor)->getStatusCode())->toBe(403);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'organizer')", [$id]);
    expect($read($path)->getStatusCode())->toBe(503);
});

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $actors = "SELECT id FROM identity_account WHERE email_key IN ('owner@booking-http.example.test','colleague@booking-http.example.test')";
    $orders = "SELECT id FROM booking_order WHERE owner_id IN ($actors)";
    $places = "SELECT id FROM booking_registration WHERE order_id IN ($orders)";
    $payments = "SELECT id FROM payment_creation WHERE order_id IN ($orders)";
    $refunds = "SELECT id FROM payment_refund WHERE payment_id IN ($payments)";
    $cancellations = "SELECT id FROM booking_cancellation WHERE order_id IN ($orders)";
    $db->executeStatement("DELETE FROM operations_audit WHERE actor_account_id IN ($actors) AND action = 'finance.retry'");
    $notices = "SELECT n.id FROM notification_delivery n
        WHERE n.cause IN (SELECT prefix || b.id::text FROM ($orders) b
            CROSS JOIN (VALUES ('booking-confirmed:'), ('booking-expired:')) p(prefix)
            UNION ALL SELECT 'booking-cancelled:' || c.id::text FROM ($cancellations) c)";
    $related = "(message_type='payment.create' AND reference_id IN ($payments))
        OR (message_type='payment.refund' AND reference_id IN ($refunds))
        OR (message_type='booking.expire' AND reference_id IN ($orders))
        OR (message_type='notification.send' AND reference_id IN ($notices))";
    $db->executeStatement("DELETE FROM background_delivery WHERE intent_id IN (SELECT id FROM background_outbox WHERE $related)");
    $db->executeStatement("DELETE FROM background_outbox WHERE $related");
    $db->executeStatement("DELETE FROM notification_delivery WHERE id IN ($notices)");
    $db->executeStatement("DELETE FROM payment_refund_allocation WHERE refund_id IN ($refunds)");
    $db->executeStatement("DELETE FROM payment_refund WHERE id IN ($refunds)");
    $db->executeStatement("DELETE FROM booking_cancellation_registration WHERE cancellation_id IN ($cancellations)");
    $db->executeStatement("DELETE FROM booking_cancellation WHERE id IN ($cancellations)");
    $db->executeStatement("DELETE FROM booking_expiry_schedule WHERE order_id IN ($orders)");
    $db->executeStatement("DELETE FROM payment_creation WHERE order_id IN ($orders)");
    $db->executeStatement("DELETE FROM command_receipt WHERE actor_id IN ($actors)");
    $db->executeStatement("DELETE FROM booking_registration_period WHERE registration_id IN ($places)");
    $db->executeStatement("DELETE FROM booking_registration WHERE order_id IN ($orders)");
    $db->executeStatement("DELETE FROM booking_order WHERE owner_id IN ($actors)");
    $db->executeStatement("DELETE FROM identity_proof WHERE account_id IN ($actors)");
    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id IN ($actors)");
    $db->executeStatement("DELETE FROM identity_account WHERE id IN ($actors)");
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('DELETE FROM content_outbox');
    $db->executeStatement('UPDATE content_sync_state SET generation=0, checksum=NULL, source_created_at=NULL WHERE id=1');
    $db->executeStatement("DELETE FROM api_rate_limit WHERE bucket_key LIKE 'identity-login-%' OR bucket_key LIKE 'identity-verify-%' OR bucket_key LIKE 'booking-%'");
});

it('accepts an audited retry only for an original failed financial operation without changing the order', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $actor = seedBookingHttp($db, true);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    $response = bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), ['HTTP_IDEMPOTENCY_KEY' => 'original-operation']);
    expect($response->getStatusCode())->toBe(201);
    $order = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['orderId'];
    $originalPayment = "SELECT id, provider_key, encode(request_hash, 'hex') AS request_hash, stage FROM payment_creation WHERE order_id = ?";
    $original = $db->fetchAssociative($originalPayment, [$order]);
    $operation = $original['id'];
    $path = 'admin/operations/'.$operation.'/retry';
    $retry = static fn (string $key = 'resume-payment', string $body = '', ?string $uri = null): Response => bookingHttpRequest($client, $uri ?? $path, $csrf, $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);
    expect($retry()->getStatusCode())->toBe(403);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$actor]);
    expect($retry()->getStatusCode())->toBe(409)
        ->and($retry(body: '{"status":"paid"}')->getStatusCode())->toBe(400)
        ->and($retry('comma,separated')->getStatusCode())->toBe(400)
        ->and($retry(uri: 'admin/operations/00000000-0000-4000-8000-000000000099/retry')->getStatusCode())->toBe(404)
        ->and(bookingHttpRequest($client, $path, 'stale', '', ['HTTP_IDEMPOTENCY_KEY' => 'resume-payment'])->getStatusCode())->toBe(403);

    $intent = $db->fetchOne("SELECT id FROM background_outbox WHERE message_type = 'payment.create' AND reference_id = ?", [$operation]);
    $db->executeStatement(<<<'SQL'
        INSERT INTO background_delivery (consumer, intent_id, stage, attempts, error_code)
        VALUES ('payment', ?, 'failure_reported', 6, 'transient_handler_failure')
        SQL, [$intent]);
    $response = $retry();
    expect($response->getStatusCode())->toBe(202)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
    $accepted = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($accepted)->toMatchArray(['operationId' => $operation, 'status' => 'accepted'])
        ->and($accepted['retryId'])->toBeString()->not->toBe($intent)
        ->and($retry()->getContent())->toBe($response->getContent())
        ->and($retry('second-retry')->getStatusCode())->toBe(409)
        ->and($retry(uri: 'admin/operations/00000000-0000-4000-8000-000000000099/retry')->getStatusCode())->toBe(409);
    expect($db->fetchAssociative('SELECT message_type, schema_version, reference_id, delivery_intent_id FROM background_outbox WHERE id = ?', [$accepted['retryId']]))
        ->toBe(['message_type' => 'payment.create', 'schema_version' => 1, 'reference_id' => $operation, 'delivery_intent_id' => null])
        ->and($db->fetchAllAssociative("SELECT actor_account_id, target_id, subject, result FROM operations_audit WHERE target_id = ? AND action = 'finance.retry'", [$operation]))
        ->toBe([['actor_account_id' => $actor, 'target_id' => $operation, 'subject' => 'payment.create', 'result' => 'accepted']])
        ->and($db->fetchAssociative($originalPayment, [$order]))->toBe($original)
        ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$order]))->toBe('held')
        ->and($db->fetchOne('SELECT status FROM booking_registration WHERE order_id = ?', [$order]))->toBe('held');

    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role = 'admin'", [$actor]);
    expect($retry()->getStatusCode())->toBe(403);
});

it('returns bounded and redacted delivery history only to a current administrator', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $actor = seedBookingHttp($db, true);
    $read = static function (string $id) use ($client): Response {
        $client->request('GET', 'https://api.eventhub.example.test/api/admin/operations/'.$id);

        return $client->getResponse();
    };
    $unknown = '00000000-0000-4000-8000-000000000099';
    expect($read($unknown)->getStatusCode())->toBe(401);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    $booking = bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), ['HTTP_IDEMPOTENCY_KEY' => 'operation-history']);
    expect($booking->getStatusCode())->toBe(201);
    $order = json_decode($booking->getContent(), true, flags: JSON_THROW_ON_ERROR)['orderId'];
    $id = $db->fetchOne('SELECT id FROM payment_creation WHERE order_id = ?', [$order]);
    expect($read($id)->getStatusCode())->toBe(403)
        ->and($read($unknown)->getStatusCode())->toBe(403);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$actor]);

    $original = $db->fetchOne("SELECT id FROM background_outbox WHERE message_type = 'payment.create' AND reference_id = ?", [$id]);
    $db->executeStatement(<<<'SQL'
        INSERT INTO background_delivery (consumer, intent_id, stage, attempts, error_code)
        VALUES ('payment', ?, 'failure_reported', 6, 'external_outcome_unknown')
        SQL, [$original]);
    $response = $read($id);
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
    $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($body)->toMatchArray([
        'operationId' => $id, 'kind' => 'payment.create', 'stage' => 'planned',
        'code' => 'external_outcome_unknown', 'historyTruncated' => false,
    ])->and($body['history'])->toHaveCount(1)
        ->and($body['history'][0])->toMatchArray(['mode' => 'original', 'stage' => 'failure_reported', 'code' => 'external_outcome_unknown']);
    expect(array_keys($body))->toBe(['operationId', 'kind', 'stage', 'code', 'history', 'historyTruncated'])
        ->and(array_keys($body['history'][0]))->toBe(['mode', 'stage', 'code', 'queuedAt', 'updatedAt']);

    $retry = bookingHttpRequest($client, 'admin/operations/'.$id.'/retry', $csrf, '', ['HTTP_IDEMPOTENCY_KEY' => 'operation-history-retry']);
    expect($retry->getStatusCode())->toBe(202);
    $body = json_decode($read($id)->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($body['history'])->toHaveCount(2)
        ->and($body['history'][0])->toMatchArray(['mode' => 'operator_retry', 'stage' => 'queued', 'code' => null])
        ->and($body['history'][1]['code'])->toBe('external_outcome_unknown');

    $db->executeStatement(<<<'SQL'
        INSERT INTO background_outbox (intent_key, message_type, schema_version, reference_id, created_at, error_code)
        SELECT 'operator-retry:' || CAST(? AS text) || ':test-' || n, 'payment.create', 1, ?,
            statement_timestamp() + n * interval '1 second', 'secret@provider.example.test'
        FROM generate_series(1, 21) n
        SQL, [$original, $id]);
    $response = $read($id);
    $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($body['history'])->toHaveCount(20)
        ->and($body['historyTruncated'])->toBeTrue()
        ->and($body['code'])->toBe('other')
        ->and($response->getContent())->not->toContain('secret@provider.example.test', 'eventhub-payment-', $actor);
    expect($read($unknown)->getStatusCode())->toBe(404)
        ->and($read('not-a-uuid')->getStatusCode())->toBe(400);
    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role = 'admin'", [$actor]);
    $denied = $read($id);
    expect($denied->getStatusCode())->toBe(403)
        ->and($denied->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($denied->headers->get('X-Robots-Tag'))->toBe('noindex');
});

it('denies booking before email proof and accepts the same intent only after verification and a new login', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $id = seedBookingHttp($db, false);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    $headers = ['HTTP_IDEMPOTENCY_KEY' => 'verify-then-book'];
    $blocked = bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), $headers);
    expect($blocked->getStatusCode())->toBe(403)
        ->and(json_decode($blocked->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('EMAIL_VERIFICATION_REQUIRED')
        ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$id]))->toBe(0)
        ->and($db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$id]))->toBe(0);

    $proof = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $db->executeStatement("INSERT INTO identity_proof (account_id, purpose, digest, expires_at)
        VALUES (?, 'verify_email', decode(?, 'hex'), statement_timestamp() + interval '1 minute')", [$id, hash('sha256', $proof)]);
    $verified = bookingHttpRequest($client, 'identity/email-verifications', $csrf,
        json_encode(['proof' => $proof, 'password' => 'confirmed fixture password'], JSON_THROW_ON_ERROR));
    expect($verified->getStatusCode())->toBe(204);
    expect(bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), $headers)->getStatusCode())->toBe(401);

    $csrf = bookingHttpLogin($client, 'confirmed fixture password');
    $accepted = bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), $headers);
    expect($accepted->getStatusCode())->toBe(201)
        ->and($accepted->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($accepted->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and(json_decode($accepted->getContent(), true, flags: JSON_THROW_ON_ERROR)['state']['status'])->toBe('held');
    $logs = json_encode(self::getContainer()->get('monolog.handler.test_capture')->getRecords(), JSON_THROW_ON_ERROR);
    expect($logs)->toContain('booking_accepted', $accepted->headers->get('X-Request-ID'), json_decode($accepted->getContent(), true, flags: JSON_THROW_ON_ERROR)['orderId'])
        ->not->toContain('colleague@booking-http.example.test', $proof);
    $repeat = bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), $headers);
    expect($repeat->getStatusCode())->toBe(201)
        ->and($repeat->getContent())->toBe($accepted->getContent())
        ->and($db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$id]))->toBe(1);
});

it('enforces browser security, request bounds and the source contract price conflict before writing', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $id = seedBookingHttp($db, true);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    $headers = ['HTTP_IDEMPOTENCY_KEY' => 'price-confirmation'];

    expect(bookingHttpRequest($client, 'orders', 'invalid', bookingHttpBody(), $headers)->getStatusCode())->toBe(403)
        ->and(bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), ['HTTP_ORIGIN' => 'https://other.example.test'] + $headers)->getStatusCode())->toBe(403)
        ->and(bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody())->getStatusCode())->toBe(400)
        ->and(bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), ['HTTP_IDEMPOTENCY_KEY' => 'one,two'])->getStatusCode())->toBe(400)
        ->and(bookingHttpRequest($client, 'orders', $csrf, '{', $headers)->getStatusCode())->toBe(400)
        ->and(bookingHttpRequest($client, 'orders', $csrf, str_repeat('x', 65_537), $headers)->getStatusCode())->toBe(413);
    $invalid = bookingHttpRequest($client, 'orders', $csrf, str_replace('"Colleague"', '""', bookingHttpBody()), $headers);
    expect($invalid->getStatusCode())->toBe(422)
        ->and(json_decode($invalid->getContent(), true, flags: JSON_THROW_ON_ERROR)['errors'])->toHaveKey('participants[0].name');

    $changed = bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(0), $headers);
    expect($changed->getStatusCode())->toBe(409)
        ->and($changed->headers->get('Content-Type'))->toBe('application/problem+json')
        ->and($changed->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and(json_decode($changed->getContent(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'code' => 'PRICE_CHANGED', 'currentPrice' => ['unitPriceMinor' => 19900, 'totalMinor' => 19900, 'currency' => 'RUB'],
        ])
        ->and($db->fetchOne('SELECT count(*) FROM booking_order WHERE owner_id = ?', [$id]))->toBe(0)
        ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$id]))->toBe(0);
});

it('cancels only the whole unpaid group for its owner and replays the committed release', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    seedBookingHttp($db, true);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    $created = bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), ['HTTP_IDEMPOTENCY_KEY' => 'place-before-cancellation']);
    expect($created->getStatusCode())->toBe(201);
    $orderId = json_decode($created->getContent(), true, flags: JSON_THROW_ON_ERROR)['orderId'];
    $registrationId = $db->fetchOne('SELECT id FROM booking_registration WHERE order_id = ?', [$orderId]);
    $path = 'orders/'.$orderId.'/cancellations';
    $key = ['HTTP_IDEMPOTENCY_KEY' => 'release-order'];
    $whole = '{"scope":"whole"}';
    $selected = json_encode(['scope' => 'selected', 'registrationIds' => [$registrationId]], JSON_THROW_ON_ERROR);

    expect(bookingHttpRequest($client, $path, 'not-the-csrf-token', $whole, $key)->getStatusCode())->toBe(403)
        ->and(bookingHttpRequest($client, $path, $csrf, $selected, $key)->getStatusCode())->toBe(409)
        ->and($db->fetchOne('SELECT status FROM booking_order WHERE id = ?', [$orderId]))->toBe('held');

    $response = bookingHttpRequest($client, $path, $csrf, $whole, $key);
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
    $result = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($result)->toMatchArray([
        'orderId' => $orderId,
        'releasedRegistrationIds' => [$registrationId],
        'refund' => ['status' => 'notApplicable'],
    ]);
    expect($db->fetchAssociative(<<<'SQL'
        SELECT r.status, p.end_generation, p.ended_at IS NOT NULL AS closed
        FROM booking_registration r JOIN booking_registration_period p ON r.id = p.registration_id
        WHERE r.id = ?
        SQL, [$registrationId]))->toBe(['status' => 'cancelled', 'end_generation' => 1, 'closed' => true]);
    expect(bookingHttpRequest($client, $path, $csrf, $whole, $key)->getContent())->toBe($response->getContent())
        ->and(bookingHttpRequest($client, $path, $csrf, $selected, $key)->getStatusCode())->toBe(409);
    $client->request('GET', 'https://api.eventhub.example.test/api/orders/'.$orderId);
    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'state' => ['status' => 'cancelled'],
            'allowedActions' => [],
        ]);
});

it('previews a cancellation without side effects and rejects a hold preview after payment wins', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $actor = seedBookingHttp($db, true, 172800);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    $body = '{"scope":"whole"}';
    $created = bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), ['HTTP_IDEMPOTENCY_KEY' => 'preview-place']);
    expect($created->getStatusCode())->toBe(201);
    $order = json_decode($created->getContent(), true, flags: JSON_THROW_ON_ERROR)['orderId'];
    $path = 'orders/'.$order;
    $registration = $db->fetchOne('SELECT id FROM booking_registration WHERE order_id = ?', [$order]);
    $effects = static fn (): array => $db->fetchAssociative(<<<'SQL'
        SELECT (SELECT count(*) FROM booking_cancellation WHERE order_id = ?) AS cancellations,
               (SELECT count(*) FROM command_receipt WHERE actor_id = ? AND operation = 'booking.cancel') AS receipts,
               (SELECT count(*) FROM notification_delivery) AS notices,
               (SELECT count(*) FROM background_outbox) AS outbox,
               (SELECT count(*) FROM payment_refund) AS refunds,
               (SELECT count(*) FROM booking_registration_period WHERE registration_id = ? AND end_generation IS NULL) AS open
        SQL, [$order, $actor, $registration]);
    $before = $effects();
    expect(bookingHttpRequest($client, $path.'/cancellation-previews', 'wrong-csrf', $body)->getStatusCode())->toBe(403);
    $response = bookingHttpRequest($client, $path.'/cancellation-previews', $csrf, $body);
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
    $held = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($held)->toMatchArray(['registrationIds' => [$registration], 'refund' => ['status' => 'notApplicable']])
        ->and($held['refund'])->not->toHaveKey('amountMinor')
        ->and($effects())->toBe($before)
        ->and($db->fetchOne('SELECT status FROM booking_registration WHERE id = ?', [$registration]))->toBe('held');

    $payments = self::getContainer()->get(BookingPayments::class);
    $payments->withLockedOrder($order, static function () use ($db, $order, $payments): void {
        $db->executeStatement("UPDATE payment_creation SET stage='verified',provider_status='succeeded',provider_id=gen_random_uuid() WHERE order_id=?", [$order]);
        $payments->confirmHeldOrder($order);
    });
    $paid = json_decode(bookingHttpRequest($client, $path.'/cancellation-previews', $csrf, $body)->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($paid['refund'])->toBe(['status' => 'processing', 'amountMinor' => 19900]);
    $before = $effects();
    $key = ['HTTP_IDEMPOTENCY_KEY' => 'preview-confirm'];
    $stale = bookingHttpRequest($client, $path.'/cancellations', $csrf, $body, $key + ['HTTP_CANCELLATION_PREVIEW' => $held['previewToken']]);
    expect($stale->getStatusCode())->toBe(409)
        ->and(json_decode($stale->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('CANCELLATION_PREVIEW_STALE')
        ->and($effects())->toBe($before);

    $headers = $key + ['HTTP_CANCELLATION_PREVIEW' => $paid['previewToken']];
    $accepted = bookingHttpRequest($client, $path.'/cancellations', $csrf, $body, $headers);
    expect($accepted->getStatusCode())->toBe(200)
        ->and($db->fetchOne('SELECT status FROM booking_registration WHERE id = ?', [$registration]))->toBe('cancelled')
        ->and(bookingHttpRequest($client, $path.'/cancellations', $csrf, $body, $headers)->getContent())->toBe($accepted->getContent())
        ->and(bookingHttpRequest($client, $path.'/cancellations', $csrf, $body, $key)->getStatusCode())->toBe(409);
});

it('keeps HTTP cancellation, expiry and payment workers moving during a 20 to 30 second SMTP conversation', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    seedBookingHttp($db, true);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    $place = static function (string $key, string $body) use ($client, $csrf): string {
        $response = bookingHttpRequest($client, 'orders', $csrf, $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);
        expect($response->getStatusCode())->toBe(201);

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['orderId'];
    };
    $expired = $place('slow-smtp-due', str_replace('colleague@', 'expired@', bookingHttpBody()));
    $paid = $place('slow-smtp-payment', str_replace('colleague@', 'payable@', bookingHttpBody()));
    $db->executeStatement("UPDATE booking_order SET created_at=statement_timestamp()-INTERVAL '900 seconds',
        hold_expires_at=statement_timestamp() WHERE id=?", [$expired]);
    $items = Fixture::items();
    $items[2] = array_replace($items[2], [
        'priceMinor' => 0,
        'startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 7200),
        'registrationOpensAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200),
    ]);
    $snapshot = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'test-read-key');
    expect((new ContentSynchronizer($db, $snapshot, new SnapshotStore($db)))->once())->toBe('applied');
    $free = $place('slow-smtp-free', bookingHttpBody(0));
    $notice = $db->fetchOne("SELECT id FROM notification_delivery WHERE cause=? AND recipient='colleague@booking-http.example.test'",
        ['booking-confirmed:'.$free]);
    $operation = $db->fetchOne('SELECT id FROM payment_creation WHERE order_id=?', [$paid]);
    expect(self::getContainer()->get(ScheduleBookingExpiry::class)->once(10))->toBe(1);
    $transport = new BackgroundAmqp(BackgroundProbe::dsn());
    $transport->setup();
    $publish = static function (string $type, string $reference) use ($db, $transport): string {
        $id = $db->fetchOne('SELECT id FROM background_outbox WHERE message_type=? AND reference_id=?', [$type, $reference]);
        expect($transport->publish(new OutboxClaim($id, $type, 1, $reference, 'smtp-isolation', 1)))->toBe(PublishOutcome::Confirmed);

        return $id;
    };
    $noticeIntent = $publish('notification.send', $notice);
    $publish('booking.expire', $expired);
    $publish('payment.create', $operation);
    $console = static fn (string $command): Process => new Process(
        [PHP_BINARY, 'bin/console', $command, '--once', '--env=test', '--no-interaction'], dirname(__DIR__, 2), timeout: 35,
    );
    $worker = $console('app:notifications:consume');
    $http = HttpClient::create(['timeout' => 2, 'max_duration' => 3]);
    $toxic = 'http://toxiproxy:8474/proxies/smtp/toxics';
    $gateway = HttpClient::create(['base_uri' => (string) getenv('GATEWAY_API_URL'), 'timeout' => 2, 'max_duration' => 3]);
    $chaos = $gateway->request('GET', '/_admin/chaos')->toArray();
    try {
        $gateway->request('PUT', '/_admin/chaos', ['json' => ['latency_max_ms' => 0, 'error_rate' => 0, 'timeout_rate' => 0]])->getContent();
        $http->request('POST', $toxic, ['json' => [
            'name' => 'booking-concurrent-smtp',
            'type' => 'latency',
            'stream' => 'downstream',
            'attributes' => ['latency' => 4000],
        ]])->getContent();
        $started = microtime(true);
        $worker->start();
        do {
            $claimed = 'processing' === $db->fetchOne('SELECT stage FROM background_delivery WHERE intent_id=?', [$noticeIntent]);
            if ($claimed) {
                break;
            }
            usleep(25_000);
        } while ($worker->isRunning() && microtime(true) - $started < 5);
        expect($claimed)->toBeTrue();
        $headers = ['HTTP_IDEMPOTENCY_KEY' => 'slow-smtp-cancel'];
        $path = 'orders/'.$free.'/cancellations';
        $cancel = bookingHttpRequest($client, $path, $csrf, '{"scope":"whole"}', $headers);
        expect($cancel->getStatusCode())->toBe(200)
            ->and(bookingHttpRequest($client, $path, $csrf, '{"scope":"whole"}', $headers)->getContent())->toBe($cancel->getContent());
        $console('app:booking:consume-expiry')->mustRun();
        $console('app:payments:consume')->mustRun();
        expect($db->fetchOne('SELECT status FROM booking_order WHERE id=?', [$expired]))->toBe('expired')
            ->and($db->fetchOne('SELECT status FROM booking_order WHERE id=?', [$free]))->toBe('cancelled')
            ->and($db->fetchOne('SELECT provider_id FROM payment_creation WHERE id=?', [$operation]))->toBeString()
            ->and($db->fetchOne('SELECT stage FROM notification_delivery WHERE id=?', [$notice]))->toBe('pending')
            ->and($worker->isRunning())->toBeTrue();
        expect($worker->wait())->toBe(0)
            ->and(microtime(true) - $started)->toBeGreaterThanOrEqual(20)->toBeLessThan(31)
            ->and($db->fetchOne('SELECT stage FROM notification_delivery WHERE id=?', [$notice]))->toBe('sent')
            ->and($db->fetchOne('SELECT count(*) FROM booking_cancellation WHERE order_id=?', [$free]))->toBe(1)
            ->and($db->fetchOne('SELECT count(*) FROM background_outbox WHERE reference_id=?', [$notice]))->toBe(1);
    } finally {
        $worker->stop(0);
        $http->request('DELETE', $toxic.'/booking-concurrent-smtp')->getStatusCode();
        $gateway->request('PUT', '/_admin/chaos', ['json' => $chaos])->getContent();
        foreach (['notification', 'expiry', 'payment'] as $queue) {
            BackgroundProbe::queue('eventhub.background.'.$queue)->purge();
        }
    }
})->skip('1' !== getenv('API_TEST_PAYMENT_GATEWAY'), 'Requires a dedicated payment gateway with test controls.');

it('scopes own-order continuations and reveals only the verified colleagues registration', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    seedBookingHttp($db, true, 172800);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    $email = 'colleague@booking-http.example.test';
    $member = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale)
        VALUES (?, ?, 'Colleague', ?, 'en') RETURNING id
        SQL, [$email, $email, password_hash('colleague fixture password', PASSWORD_ARGON2ID)]);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'participant')", [$member]);
    $group = json_decode(bookingHttpBody(), true, flags: JSON_THROW_ON_ERROR);
    $group['participants'][] = ['name' => 'Private other guest', 'email' => 'other@booking-http.example.test'];
    $first = bookingHttpRequest($client, 'orders', $csrf, json_encode($group, JSON_THROW_ON_ERROR), ['HTTP_IDEMPOTENCY_KEY' => 'workspace-first']);
    expect($first->getStatusCode())->toBe(201);
    $owned = json_decode($first->getContent(), true, flags: JSON_THROW_ON_ERROR)['orderId'];
    $next = bookingHttpRequest($client, 'orders', $csrf, str_replace('colleague@', 'second@', bookingHttpBody()),
        ['HTTP_IDEMPOTENCY_KEY' => 'workspace-second']);
    expect($next->getStatusCode())->toBe(201);
    $newest = json_decode($next->getContent(), true, flags: JSON_THROW_ON_ERROR)['orderId'];
    $read = static function (string $path) use ($client): Response {
        $client->request('GET', 'https://api.eventhub.example.test/api/'.$path);

        return $client->getResponse();
    };
    $list = $read('me/orders?pageSize=1');
    expect($list->getStatusCode())->toBe(200)
        ->and($list->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and($list->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $page = json_decode($list->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($page['items'], 'orderId'))->toBe([$newest])
        ->and($page['items'][0]['paymentStatus'])->toBe('preparing')
        ->and($page['nextCursor'])->toBeString()
        ->and($list->getContent())->not->toContain('@', 'redirectUrl');
    $cursor = rawurlencode($page['nextCursor']);
    expect($read('me/registrations?pageSize=1&cursor='.$cursor)->getStatusCode())->toBe(400);
    expect($read('me/orders?pageSize=101')->getStatusCode())->toBe(400)
        ->and($read('me/orders?cursor[]=fake')->getStatusCode())->toBe(400)
        ->and($read('me/orders?pageSize=1&cursor='.$cursor.'0')->getStatusCode())->toBe(400);
    $ownerRegistrations = $read('me/registrations');
    expect($ownerRegistrations->getStatusCode())->toBe(200)
        ->and(json_decode($ownerRegistrations->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'])->toBe([]);
    expect(json_decode($read('me/orders?pageSize=1&cursor='.$cursor)->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'][0]['orderId'])->toBe($owned)
        ->and($read('orders/'.$owned)->getStatusCode())->toBe(200)
        ->and($read('orders/'.$owned.'/payment')->getStatusCode())->toBe(200);

    $memberCsrf = bookingHttpLogin($client, 'colleague fixture password', $email);
    $beforeProof = $read('me/registrations');
    expect($beforeProof->getStatusCode())->toBe(200)
        ->and(json_decode($beforeProof->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'])->toBe([]);
    $proof = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $db->executeStatement("INSERT INTO identity_proof (account_id, purpose, digest, expires_at)
        VALUES (?, 'verify_email', decode(?, 'hex'), statement_timestamp() + interval '1 minute')", [$member, hash('sha256', $proof)]);
    expect(bookingHttpRequest($client, 'identity/email-verifications', $memberCsrf,
        json_encode(['proof' => $proof, 'password' => 'verified colleague password'], JSON_THROW_ON_ERROR))->getStatusCode())->toBe(204);
    $memberCsrf = bookingHttpLogin($client, 'verified colleague password', $email);
    expect($read('me/orders?pageSize=1&cursor='.$cursor)->getStatusCode())->toBe(400);
    $own = $read('me/registrations');
    expect($own->getStatusCode())->toBe(200)
        ->and($own->getContent())->not->toContain('@', 'Private other guest', 'redirectUrl', 'totalMinor', '19900');
    $items = json_decode($own->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'];
    expect($items)->toHaveCount(1)->and($items[0])->toMatchArray(['orderId' => $owned, 'status' => 'held', 'allowedActions' => [], 'refundStatus' => 'none']);
    expect($items[0])->not->toHaveKey('eventTimeZone');
    $db->executeStatement("UPDATE content_document SET document=jsonb_set(document, '{status}', '\"hidden\"') WHERE kind='event' AND id=?", [Fixture::EVENT]);
    $withZone = $read('me/registrations?includeVenueTimeZone=true');
    expect($withZone->getStatusCode())->toBe(200)
        ->and(json_decode($withZone->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'])
        ->toBe([$items[0] + ['eventTimeZone' => 'Europe/Moscow']])
        ->and($withZone->getContent())->not->toContain('@', 'Private other guest', 'totalMinor')
        ->and($read('me/registrations?includeVenueTimeZone=false')->getContent())->toBe($own->getContent())
        ->and($read('me/registrations?includeVenueTimeZone[]=true')->getStatusCode())->toBe(400);
    $db->executeStatement("UPDATE content_document SET document=jsonb_set(document, '{status}', '\"published\"') WHERE kind='event' AND id=?", [Fixture::EVENT]);
    foreach (['orders/'.$owned, 'orders/'.$owned.'/payment'] as $path) {
        $denied = $read($path);
        expect($denied->getStatusCode())->toBe(404)
            ->and($denied->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and(json_decode($denied->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('ORDER_NOT_FOUND');
    }
    $db->executeStatement("UPDATE payment_creation SET stage='verified',provider_status='succeeded',provider_id=gen_random_uuid() WHERE order_id=?", [$owned]);
    $payments = self::getContainer()->get(BookingPayments::class);
    $payments->withLockedOrder($owned, static fn () => $payments->confirmHeldOrder($owned));
    $ownConfirmed = json_decode($read('me/registrations')->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'];
    expect($ownConfirmed[0])->toMatchArray(['status' => 'confirmed', 'allowedActions' => ['cancelRegistration']]);
    $selection = json_encode(['scope' => 'selected', 'registrationIds' => [$items[0]['registrationId']]], JSON_THROW_ON_ERROR);
    $previewPath = 'orders/'.$owned.'/cancellation-previews';
    expect(bookingHttpRequest($client, $previewPath, $memberCsrf, '{"scope":"whole"}')->getStatusCode())->toBe(404);
    $response = bookingHttpRequest($client, $previewPath, $memberCsrf, $selection);
    expect($response->getStatusCode())->toBe(200);
    $preview = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($preview['registrationIds'])->toBe([$items[0]['registrationId']])
        ->and($preview['refund'])->toBe(['status' => 'processing']);
    $release = bookingHttpRequest($client, 'orders/'.$owned.'/cancellations', $memberCsrf, $selection,
        ['HTTP_IDEMPOTENCY_KEY' => 'workspace-attendee-cancel', 'HTTP_CANCELLATION_PREVIEW' => $preview['previewToken']]);
    expect($release->getStatusCode())->toBe(200)
        ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE order_id=? AND status='confirmed'", [$owned]))->toBe(1);
    $after = json_decode($read('me/registrations')->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'];
    expect($after[0])->toMatchArray(['status' => 'cancelled', 'allowedActions' => [], 'refundStatus' => 'processing']);
    bookingHttpLogin($client, 'original fixture password');
    $ownerOrders = json_decode($read('me/orders')->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'];
    expect($ownerOrders[1])->toMatchArray(['orderId' => $owned, 'status' => 'confirmed', 'paymentStatus' => 'succeeded', 'refundProcessing' => true]);
    $refund = $db->fetchOne('SELECT r.id FROM payment_refund r JOIN payment_creation p ON p.id = r.payment_id WHERE p.order_id = ?', [$owned]);
    expect($read('admin/operations/'.$refund)->getStatusCode())->toBe(403);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role)
        SELECT id, 'admin' FROM identity_account WHERE email_key = 'owner@booking-http.example.test'");
    $diagnostics = $read('admin/operations/'.$refund);
    expect($diagnostics->getStatusCode())->toBe(200)
        ->and(json_decode($diagnostics->getContent(), true, flags: JSON_THROW_ON_ERROR))
        ->toMatchArray(['operationId' => $refund, 'kind' => 'payment.refund', 'stage' => 'planned', 'code' => null]);
});

it('returns a live public count but never shares withdrawn content with the next guest', function (): void {
    $owner = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    seedBookingHttp($db, true);
    $when = self::getContainer()->get(EventConditionsProvider::class)->known(Fixture::EVENT);
    $csrf = bookingHttpLogin($owner, 'original fixture password');
    $base = 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT;
    $get = static function (KernelBrowser $client, string $url): Response {
        $client->request('GET', $url);

        return $client->getResponse();
    };
    $availability = $get($owner, $base.'/availability');
    expect($availability->getStatusCode())->toBe(200)
        ->and($availability->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and(json_decode($availability->getContent(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'remainingPlaces' => 25, 'registrationState' => 'open', 'timeZone' => 'Europe/Moscow',
        ]);
    $order = bookingHttpRequest($owner, 'orders', $csrf, bookingHttpBody(), ['HTTP_IDEMPOTENCY_KEY' => 'catalog-hold']);
    expect($order->getStatusCode())->toBe(201);
    $orderId = json_decode($order->getContent(), true, flags: JSON_THROW_ON_ERROR)['orderId'];
    expect(json_decode($get($owner, $base.'/availability')->getContent(), true, flags: JSON_THROW_ON_ERROR)['remainingPlaces'])->toBe(24);

    $items = Fixture::items();
    $items[2] = array_replace($items[2], [
        'title' => ['ru' => 'Скрытое название', 'en' => 'Unlisted title'],
        'cover' => ['url' => 'https://cms.example.test/private-cover.webp', 'mediaType' => 'image/webp', 'sizeBytes' => 50,
            'alt' => ['ru' => 'Скрытая обложка', 'en' => 'Unlisted cover']],
        'status' => 'hidden',
        'startsAt' => $when->startsAt->format('Y-m-d\TH:i:s\Z'),
        'registrationOpensAt' => $when->registrationOpensAt->format('Y-m-d\TH:i:s\Z'),
    ]);
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'test-read-key');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
    $detail = $get($owner, $base.'?locale=en');
    $card = json_decode($detail->getContent(), true, flags: JSON_THROW_ON_ERROR)['card'];
    expect($detail->getStatusCode())->toBe(200)
        ->and($detail->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and($detail->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($card)->toMatchArray([
            'title' => 'Unlisted title',
            'cover' => ['url' => 'https://cms.example.test/private-cover.webp', 'alt' => 'Unlisted cover'],
        ])->and($card['availability'])->toMatchArray([
            'registrationState' => 'withdrawn',
            'remainingPlaces' => 24,
        ]);
    $withdrawn = ['visibility' => 'withdrawn', 'eventId' => Fixture::EVENT];
    $guest = new KernelBrowser(self::$kernel);
    foreach ([$base.'?locale=en', $base.'/availability'] as $url) {
        $stub = $get($guest, $url);
        expect($stub->getStatusCode())->toBe(200)
            ->and($stub->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($stub->headers->get('X-Robots-Tag'))->toBe('noindex')
            ->and(json_decode($stub->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe($withdrawn);
    }
    $cookie = $owner->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test');
    $dir = sys_get_temp_dir().'/eventhub-catalog-cache-'.bin2hex(random_bytes(12));
    $store = new Store($dir);
    $proxy = new HttpCache(self::$kernel, $store, options: ['default_ttl' => 600]);
    try {
        $url = $base.'?locale=en';
        $session = Request::create($url, cookies: ['eventhub_session' => $cookie->getValue()]);
        $public = Request::create($url);
        $throughProxy = $proxy->handle($session);
        expect($throughProxy->getStatusCode())->toBe(200)
            ->and($throughProxy->getContent())->toContain('Unlisted title')
            ->and($throughProxy->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($store->lookup($session))->toBeNull();
        $anonymous = $proxy->handle($public);
        expect($anonymous->getStatusCode())->toBe(200)
            ->and(json_decode($anonymous->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe($withdrawn)
            ->and($store->lookup($public))->toBeNull();
    } finally {
        new Filesystem()->remove($dir);
    }
    $unknown = str_replace(Fixture::EVENT, '00000000-0000-4000-8000-000000000098', $base);
    expect($get($guest, $unknown.'?locale=en')->getStatusCode())->toBe(404);

    $db->executeStatement("UPDATE booking_order SET created_at=statement_timestamp()-INTERVAL '900 seconds',
        hold_expires_at=statement_timestamp() WHERE id=?", [$orderId]);
    expect(json_decode($get($owner, $base.'?locale=en')->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe($withdrawn);
    $cancel = bookingHttpRequest($owner, 'orders/'.$orderId.'/cancellations', $csrf, '{"scope":"whole"}', ['HTTP_IDEMPOTENCY_KEY' => 'catalog-cancel']);
    expect($cancel->getStatusCode())->toBe(200)
        ->and(json_decode($get($owner, $base.'?locale=en')->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe($withdrawn);
});

it('filters sold out events before paging and clamps the next availability response after a capacity decrease', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    seedBookingHttp($db, true);
    $event = self::getContainer()->get(EventConditionsProvider::class)->known(Fixture::EVENT);
    $items = Fixture::items();
    $items[2]['startsAt'] = $event->startsAt->format('Y-m-d\TH:i:s\Z');
    $items[2]['registrationOpensAt'] = $event->registrationOpensAt->format('Y-m-d\TH:i:s\Z');
    $second = '00000000-0000-4000-8000-000000000004';
    $items[] = array_replace($items[2], ['id' => $second]);
    $items[2]['capacity'] = 2;
    $apply = static function (array $documents) use ($db): void {
        $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($documents)), new SnapshotSchema('https://cms.example.test'), 'test-read-key');
        expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('applied');
    };
    $apply($items);
    $get = static function (string $path) use ($client): array {
        $client->request('GET', 'https://api.eventhub.example.test/api/events'.$path);
        $response = $client->getResponse();
        expect($response->getStatusCode())->toBe(200)
            ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    };
    $list = static fn (): array => $get('?locale=en&onlyAvailable=true&pageSize=1');
    expect($list()['items'][0]['availability'])->toMatchArray(['eventId' => Fixture::EVENT, 'remainingPlaces' => 2]);
    $availabilityPath = '/'.Fixture::EVENT.'/availability';
    $before = $get($availabilityPath);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    $group = json_decode(bookingHttpBody(), true, flags: JSON_THROW_ON_ERROR);
    $group['participants'][] = ['name' => 'Another attendee', 'email' => 'other@booking-http.example.test'];
    $order = bookingHttpRequest($client, 'orders', $csrf, json_encode($group, JSON_THROW_ON_ERROR), ['HTTP_IDEMPOTENCY_KEY' => 'catalog-fill']);
    expect($order->getStatusCode())->toBe(201);
    $full = $list();
    expect($full['items'][0]['availability']['eventId'])->toBe($second)->and($full['nextCursor'])->toBeNull();
    time_nanosleep(5, 0);
    $poll = $get($availabilityPath);
    expect($poll)->toMatchArray(['registrationState' => 'soldOut', 'remainingPlaces' => 0])
        ->and(new DateTimeImmutable($poll['serverNow']) >= new DateTimeImmutable($before['serverNow'])->modify('+5 seconds'))->toBeTrue();

    $items[2]['capacity'] = 1;
    $apply($items);
    expect($get($availabilityPath))->toMatchArray(['registrationState' => 'soldOut', 'remainingPlaces' => 0])
        ->and($db->fetchOne("SELECT count(*) FROM booking_registration WHERE event_id=? AND status='held'", [Fixture::EVENT]))->toBe(2);
});

it('serves the accepted list and admits known sales after API restart while CMS remains unreachable', function (): void {
    self::createClient();
    $db = self::getContainer()->get(Connection::class);
    seedBookingHttp($db, true);
    $generation = self::getContainer()->get(EventConditionsProvider::class)->known(Fixture::EVENT)->generation;
    $db->executeStatement("UPDATE content_sync_state SET last_success_at = statement_timestamp() - INTERVAL '2 days' WHERE id=1");
    self::ensureKernelShutdown();
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $consumer = new SnapshotConsumer(HttpClient::create(), new SnapshotSchema('https://cms.example.test'),
        'test-read-key', origin: 'https://127.0.0.1:1');
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBe('upstream_unavailable');
    $base = 'https://api.eventhub.example.test/api/events';
    $client->request('GET', $base.'?locale=en');
    $list = $client->getResponse();
    expect($list->getStatusCode())->toBe(200)
        ->and(json_decode($list->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'][0]['title'])->toBe('Title');
    $client->request('GET', $base.'/00000000-0000-4000-8000-000000000099?locale=en');
    expect($client->getResponse()->getStatusCode())->toBe(404);
    $csrf = bookingHttpLogin($client, 'original fixture password');
    $order = bookingHttpRequest($client, 'orders', $csrf, bookingHttpBody(), ['HTTP_IDEMPOTENCY_KEY' => 'catalog-stale-admit']);
    expect($order->getStatusCode())->toBe(201);
    $id = json_decode($order->getContent(), true, flags: JSON_THROW_ON_ERROR)['orderId'];
    expect($db->fetchOne('SELECT content_generation FROM booking_order WHERE id=?', [$id]))->toBe($generation);
});

it('shares booking admission between independent API processes without blocking distinct accounts on the same NAT', function (): void {
    $browser = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    seedBookingHttp($db, true);
    $ownerCsrf = bookingHttpLogin($browser, 'original fixture password');
    $ownerSession = $browser->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test')->getValue();
    $member = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key,delivery_email,display_name,password_hash,locale,email_verified_at)
        VALUES ('colleague@booking-http.example.test','colleague@booking-http.example.test','Verified',?,'en',statement_timestamp())
        RETURNING id
        SQL, [password_hash('colleague fixture password', PASSWORD_ARGON2ID)]);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'participant')", [$member]);
    $memberBrowser = new KernelBrowser(self::$kernel);
    $memberCsrf = bookingHttpLogin($memberBrowser, 'colleague fixture password', 'colleague@booking-http.example.test');
    $memberSession = $memberBrowser->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test')->getValue();
    $request = static function (string $session, string $csrf, string $forwarded, string $key, string $body): array {
        $probe = new Process([PHP_BINARY, 'tests/Support/booking-rate-http-probe.php'], dirname(__DIR__, 2), env: [
            'API_TRUSTED_PROXIES' => '',
            'API_RATE_LIMIT_PROFILES' => '{"booking-account":{"limit":1,"intervalSeconds":60},"booking-network":{"limit":2,"intervalSeconds":60}}',
        ], input: json_encode(compact('session', 'csrf', 'forwarded', 'key', 'body'), JSON_THROW_ON_ERROR), timeout: 10);
        $probe->mustRun();

        return json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    };
    $first = $request($ownerSession, $ownerCsrf, '203.0.113.11', 'office-first', bookingHttpBody());
    expect($first['status'])->toBe(201);
    $retryBody = str_replace('colleague@', 'other@', bookingHttpBody());
    $blocked = $request($ownerSession, $ownerCsrf, '203.0.113.12', 'office-second', $retryBody);
    expect($blocked['pid'])->not->toBe($first['pid'])
        ->and($blocked['status'])->toBe(429)
        ->and((int) $blocked['retryAfter'])->toBeGreaterThan(0)
        ->and($blocked['body']['code'])->toBe('RATE_LIMITED');
    $second = $request($memberSession, $memberCsrf, '203.0.113.13', 'office-third', $retryBody);
    expect($second['status'])->toBe(201);
    $replay = $request($ownerSession, $ownerCsrf, '203.0.113.14', 'office-first', bookingHttpBody());
    expect($replay['status'])->toBe(201)->and($replay['body'])->toBe($first['body']);
    expect($db->fetchOne("SELECT count(*) FROM api_rate_limit WHERE bucket_key LIKE 'booking-network-%'"))->toBe(1)
        ->and($db->fetchOne("SELECT count(*) FROM command_receipt WHERE idempotency_key='office-second'"))->toBe(0);
});
