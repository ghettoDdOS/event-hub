<?php

declare(strict_types=1);

use App\Module\Booking\Service\ParticipantCsvStorage;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

function csvExportLogin(KernelBrowser $client, string $email = 'csv-export-admin@example.test'): string
{
    $client->request('GET', 'https://api.eventhub.example.test/api/csrf');
    $csrf = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
    $client->request('POST', 'https://api.eventhub.example.test/api/identity/session', server: [
        'HTTP_ORIGIN' => 'https://eventhub.example.test',
        'HTTP_X_CSRF_TOKEN' => $csrf,
        'CONTENT_TYPE' => 'application/json',
    ], content: json_encode([
        'email' => $email,
        'password' => 'csv export password',
    ], JSON_THROW_ON_ERROR));
    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_OK);

    return json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['csrf']['token'];
}

function seedCsvExportAccount(Connection $db, string $email = 'csv-export-admin@example.test', string $role = 'admin'): string
{
    $consumer = new SnapshotConsumer(
        Fixture::client(Fixture::snapshot(Fixture::items())),
        new SnapshotSchema('https://cms.example.test'),
        'test-read-key',
    );
    expect((new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once())->toBeIn(['applied', 'unchanged']);
    $id = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        VALUES (?, ?, 'CSV Export Admin', ?, 'en', statement_timestamp())
        RETURNING id
        SQL, [$email, $email, password_hash('csv export password', PASSWORD_ARGON2ID)]);
    if (!is_string($id)) {
        throw new RuntimeException('Invalid fixture account ID.');
    }
    $db->executeStatement('INSERT INTO identity_account_role (account_id, role) VALUES (?, ?)', [$id, $role]);

    return $id;
}

$cleanCsvExportFixtures = function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement("DELETE FROM api_rate_limit WHERE bucket_key LIKE 'identity-login-%'");
    $actors = "SELECT id FROM identity_account WHERE email_key LIKE 'csv-export-%@example.test'";
    $exports = "SELECT id FROM participant_csv_export WHERE actor_id IN ($actors)";
    foreach ($db->fetchFirstColumn("SELECT artifact_key FROM participant_csv_export WHERE actor_id IN ($actors) AND artifact_key IS NOT NULL") as $key) {
        self::getContainer()->get(ParticipantCsvStorage::class)->remove($key);
    }
    $db->executeStatement("DELETE FROM background_delivery WHERE intent_id IN (
        SELECT id FROM background_outbox WHERE message_type = 'participant.csv_export' AND reference_id IN ($exports))");
    $db->executeStatement("DELETE FROM background_outbox WHERE message_type = 'participant.csv_export' AND reference_id IN ($exports)");
    $db->executeStatement("DELETE FROM command_receipt WHERE actor_id IN ($actors)");
    $db->executeStatement("DELETE FROM operations_audit WHERE actor_account_id IN ($actors)");
    $db->executeStatement("DELETE FROM participant_csv_export WHERE actor_id IN ($actors)");
    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id IN ($actors)");
    $db->executeStatement("DELETE FROM identity_account WHERE id IN ($actors)");
    self::ensureKernelShutdown();
};

beforeEach($cleanCsvExportFixtures);
afterEach($cleanCsvExportFixtures);

it('creates one durable participant export for an idempotent command replay', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    seedCsvExportAccount($db);
    $csrf = csvExportLogin($client);
    $headers = [
        'HTTP_ORIGIN' => 'https://eventhub.example.test',
        'HTTP_X_CSRF_TOKEN' => $csrf,
        'HTTP_IDEMPOTENCY_KEY' => 'csv-export-first',
        'CONTENT_TYPE' => 'application/json',
    ];
    $body = json_encode(['status' => null], JSON_THROW_ON_ERROR);
    $uri = 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports';

    $client->request('POST', $uri, server: $headers, content: $body);
    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_ACCEPTED);
    $first = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    $client->request('POST', $uri, server: $headers, content: $body);
    $replay = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

    expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_ACCEPTED)
        ->and($replay['exportId'])->toBe($first['exportId'])
        ->and($db->fetchOne('SELECT count(*) FROM participant_csv_export WHERE id = ?', [$first['exportId']]))->toBe(1)
        ->and($db->fetchOne('SELECT count(*) FROM participant_csv_export WHERE event_id = ?', [Fixture::EVENT]))->toBe(1)
        ->and($db->fetchOne("SELECT count(*) FROM background_outbox WHERE message_type = 'participant.csv_export'"))->toBe(1)
        ->and($db->fetchAllAssociative("SELECT target_id, subject, result FROM operations_audit WHERE action = 'participant.csv_export.create'"))
        ->toBe([['target_id' => Fixture::EVENT, 'subject' => 'status:all', 'result' => 'accepted']]);
});

it('streams an attachment only to its owner before expiry and reports expiry without waiting for cleanup', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    $actor = seedCsvExportAccount($db);
    $clock = new MockClock('2035-12-04T12:00:00Z');
    self::getContainer()->set('clock', $clock);
    $csrf = csvExportLogin($client);
    $uri = 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports';
    $client->request('POST', $uri, server: [
        'HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $csrf,
        'HTTP_IDEMPOTENCY_KEY' => 'csv-export-download', 'CONTENT_TYPE' => 'application/json',
    ], content: '{"status":"confirmed"}');
    expect($client->getResponse()->getStatusCode())->toBe(202);
    $id = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['exportId'];
    $csv = "\xEF\xBB\xBFe-mail,имя,\"дата записи\",\"статус записи\"\r\n";
    $key = self::getContainer()->get(ParticipantCsvStorage::class)->publish($csv);
    $db->executeStatement(<<<'SQL'
        UPDATE participant_csv_export SET status = 'ready', artifact_key = ?,
            ready_at = '2035-12-03T12:00:00.000001Z', expires_at = '2035-12-04T12:00:00.000001Z' WHERE id = ?
        SQL, [$key, $id]);
    $client->request('GET', $uri.'/'.$id);
    expect(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('ready');
    $client->request('GET', $uri.'/'.$id.'/download');
    $response = $client->getResponse();
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Type'))->toBe('text/csv; charset=UTF-8')
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="participants.csv"');
    expect($client->getInternalResponse()->getContent())->toBe($csv);
    $clock->modify('+1 microsecond');
    $client->request('GET', $uri.'/'.$id);
    $state = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($state['status'])->toBe('expired')->and($state['downloadAvailable'])->toBeFalse();
    $client->request('GET', $uri.'/'.$id.'/download');
    expect($client->getResponse()->getStatusCode())->toBe(410)
        ->and($client->getResponse()->getContent())->toContain('EXPORT_EXPIRED')
        ->and($db->fetchOne("SELECT count(*) FROM operations_audit WHERE action = 'participant.csv_export.download' AND actor_account_id = ?", [$actor]))->toBe(1);
});

it('rejects a changed command under an accepted key without creating another export', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    seedCsvExportAccount($db);
    $csrf = csvExportLogin($client);
    $uri = 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports';
    $headers = ['HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $csrf,
        'HTTP_IDEMPOTENCY_KEY' => 'csv-export-conflict', 'CONTENT_TYPE' => 'application/json'];
    $client->request('POST', $uri, server: $headers, content: '{"status":"confirmed"}');
    expect($client->getResponse()->getStatusCode())->toBe(202);
    $client->request('POST', $uri, server: $headers, content: '{"status":"cancelled"}');
    expect($client->getResponse()->getStatusCode())->toBe(409)
        ->and($client->getResponse()->getContent())->toContain('IDEMPOTENCY_KEY_REUSED')
        ->and($db->fetchOne("SELECT count(*) FROM background_outbox WHERE message_type = 'participant.csv_export'"))->toBe(1);
});

it('rolls back the receipt and request when the outbox cannot commit', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    $actor = seedCsvExportAccount($db);
    $csrf = csvExportLogin($client);
    $db->executeStatement("ALTER TABLE background_outbox ADD CONSTRAINT csv_export_test_reject CHECK (message_type <> 'participant.csv_export')");
    try {
        $client->request('POST', 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports', server: [
            'HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $csrf,
            'HTTP_IDEMPOTENCY_KEY' => 'csv-export-rollback', 'CONTENT_TYPE' => 'application/json',
        ], content: '{"status":null}');
        expect($client->getResponse()->getStatusCode())->toBe(503)
            ->and($db->fetchOne('SELECT count(*) FROM participant_csv_export WHERE actor_id = ?', [$actor]))->toBe(0)
            ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$actor]))->toBe(0);
    } finally {
        $db->executeStatement('ALTER TABLE background_outbox DROP CONSTRAINT csv_export_test_reject');
    }
});

it('rechecks the live organizer assignment on create and replay while admins bypass CMS', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    $actor = seedCsvExportAccount($db, role: 'organizer');
    $oldEnv = $_ENV['CMS_READ_KEY'] ?? null;
    $oldServer = $_SERVER['CMS_READ_KEY'] ?? null;
    $_ENV['CMS_READ_KEY'] = $_SERVER['CMS_READ_KEY'] = 'csv-export-private-cms-assignment-key';
    try {
        $assigned = [$actor];
        $status = 200;
        $cms = new MockHttpClient(static function () use (&$assigned, &$status): MockResponse {
            return new MockResponse(json_encode([
                'eventId' => Fixture::EVENT, 'organizerIds' => $assigned, 'checkedAt' => '2026-12-04T12:00:00Z',
            ], JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type: application/json']]);
        });
        self::getContainer()->set('test.cms.client', $cms);
        $csrf = csvExportLogin($client);
        $create = static function (string $key = 'csv-export-permissions') use ($client, $csrf): Response {
            $client->request('POST', 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports', server: [
                'HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $csrf,
                'HTTP_IDEMPOTENCY_KEY' => $key, 'CONTENT_TYPE' => 'application/json',
            ], content: '{"status":null}');

            return $client->getResponse();
        };
        expect($create()->getStatusCode())->toBe(202);
        $export = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $stateUri = 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports/'.$export['exportId'];
        $client->request('GET', $stateUri);
        expect($client->getResponse()->getStatusCode())->toBe(200);
        $assigned = [];
        expect($create()->getStatusCode())->toBe(403);
        $client->request('GET', $stateUri);
        expect($client->getResponse()->getStatusCode())->toBe(403);
        $status = 503;
        expect($create()->getStatusCode())->toBe(503);
        $client->request('GET', $stateUri);
        expect($client->getResponse()->getStatusCode())->toBe(503);
        $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$actor]);
        $calls = $cms->getRequestsCount();
        expect($create()->getStatusCode())->toBe(202)
            ->and($cms->getRequestsCount())->toBe($calls);
        $db->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role IN ('organizer', 'admin')", [$actor]);
        $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'participant')", [$actor]);
        expect($create('csv-export-after-revoke')->getStatusCode())->toBe(403);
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

it('rejects invalid export fields before storing a receipt', function (string $body, string $field): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    $actor = seedCsvExportAccount($db);
    $csrf = csvExportLogin($client);
    $client->request('POST', 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports', server: [
        'HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $csrf,
        'HTTP_IDEMPOTENCY_KEY' => 'csv-export-invalid', 'CONTENT_TYPE' => 'application/json',
    ], content: $body);
    expect($client->getResponse()->getStatusCode())->toBe(422);
    $problem = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($problem['code'])->toBe('VALIDATION_FAILED')
        ->and($problem['errors'])->toHaveKey($field)
        ->and($db->fetchOne('SELECT count(*) FROM command_receipt WHERE actor_id = ?', [$actor]))->toBe(0);
})->with([
    'missing status' => ['{}', 'status'],
    'invalid status' => ['{"status":"all"}', 'status'],
    'non scalar status' => ['{"status":[]}', 'status'],
    'extra page' => ['{"status":null,"page":2}', 'body'],
]);

it('bounds concurrent acceptance waits without committing a duplicate command', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    $actor = seedCsvExportAccount($db);
    $csrf = csvExportLogin($client);
    $holder = DriverManager::getConnection($db->getParams());
    $holder->beginTransaction();
    $holder->executeStatement(<<<'SQL'
        INSERT INTO command_receipt (actor_id, operation, idempotency_key, request_digest, result_id, result_status)
        VALUES (?, 'participant.csv_export.create', 'csv-export-concurrent', decode(?, 'hex'), gen_random_uuid(), 202)
        SQL, [$actor, str_repeat('00', 32)]);
    $db->executeStatement("SET statement_timeout = '4s'");
    try {
        $start = microtime(true);
        $client->request('POST', 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports', server: [
            'HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $csrf,
            'HTTP_IDEMPOTENCY_KEY' => 'csv-export-concurrent', 'CONTENT_TYPE' => 'application/json',
        ], content: '{"status":null}');
        expect($client->getResponse()->getStatusCode())->toBe(409)
            ->and($client->getResponse()->getContent())->toContain('COMMAND_IN_PROGRESS')
            ->and(microtime(true) - $start)->toBeLessThan(3)
            ->and($db->fetchOne('SELECT count(*) FROM participant_csv_export WHERE actor_id = ?', [$actor]))->toBe(0);
    } finally {
        $holder->rollBack();
        $holder->close();
        $db->executeStatement('RESET statement_timeout');
    }
});

it('creates a separate participant export for an explicit new idempotency key', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    seedCsvExportAccount($db);
    $csrf = csvExportLogin($client);
    $uri = 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports';

    foreach (['csv-export-first', 'csv-export-second'] as $key) {
        $client->request('POST', $uri, server: [
            'HTTP_ORIGIN' => 'https://eventhub.example.test',
            'HTTP_X_CSRF_TOKEN' => $csrf,
            'HTTP_IDEMPOTENCY_KEY' => $key,
            'CONTENT_TYPE' => 'application/json',
        ], content: '{"status":"confirmed"}');
        expect($client->getResponse()->getStatusCode())->toBe(Response::HTTP_ACCEPTED);
    }

    expect($db->fetchOne('SELECT count(*) FROM participant_csv_export WHERE event_id = ?', [Fixture::EVENT]))->toBe(2)
        ->and($db->fetchOne("SELECT count(*) FROM background_outbox WHERE message_type = 'participant.csv_export'"))->toBe(2);
});

it('replays the current state of a completed export without requeuing it', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    seedCsvExportAccount($db);
    $csrf = csvExportLogin($client);
    $uri = 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports';
    $headers = ['HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $csrf,
        'HTTP_IDEMPOTENCY_KEY' => 'csv-export-completed-replay', 'CONTENT_TYPE' => 'application/json'];
    $client->request('POST', $uri, server: $headers, content: '{"status":null}');
    expect($client->getResponse()->getStatusCode())->toBe(202);
    $first = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    $db->executeStatement("UPDATE participant_csv_export SET status = 'failed' WHERE id = ?", [$first['exportId']]);

    $client->request('POST', $uri, server: $headers, content: '{"status":null}');
    expect($client->getResponse()->getStatusCode())->toBe(202);
    $replay = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($replay['exportId'])->toBe($first['exportId'])
        ->and($replay['status'])->toBe('failed')
        ->and($replay['downloadAvailable'])->toBeFalse()
        ->and($db->fetchOne("SELECT count(*) FROM background_outbox WHERE message_type = 'participant.csv_export'"))->toBe(1);
});

it('isolates export state and idempotency keys by owner and event even for administrators', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    seedCsvExportAccount($db);
    seedCsvExportAccount($db, 'csv-export-other@example.test');
    $csrf = csvExportLogin($client);
    $uri = 'https://api.eventhub.example.test/api/events/'.Fixture::EVENT.'/participants/exports';
    $headers = ['HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $csrf,
        'HTTP_IDEMPOTENCY_KEY' => 'csv-export-shared-key', 'CONTENT_TYPE' => 'application/json'];
    $client->request('POST', $uri, server: $headers, content: '{"status":"held"}');
    expect($client->getResponse()->getStatusCode())->toBe(202);
    $first = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    $client->request('GET', $uri.'/'.$first['exportId']);
    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe($first)
        ->and($client->getResponse()->headers->get('Cache-Control'))->toContain('no-store');

    $client->request('GET', str_replace(Fixture::EVENT, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $uri).'/'.$first['exportId']);
    expect($client->getResponse()->getStatusCode())->toBe(404);
    $client->getCookieJar()->clear();
    $headers['HTTP_X_CSRF_TOKEN'] = csvExportLogin($client, 'csv-export-other@example.test');
    $client->request('GET', $uri.'/'.$first['exportId']);
    expect($client->getResponse()->getStatusCode())->toBe(404)
        ->and($client->getResponse()->getContent())->not->toContain($first['exportId']);
    $client->request('POST', $uri, server: $headers, content: '{"status":"held"}');
    expect($client->getResponse()->getStatusCode())->toBe(202);
    $second = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($second['exportId'])->not->toBe($first['exportId'])
        ->and($db->fetchOne("SELECT count(*) FROM background_outbox WHERE message_type = 'participant.csv_export'"))->toBe(2);
});
