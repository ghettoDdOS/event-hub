<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

function roleAccount(Connection $db, string $name, bool $verified = true): string
{
    $email = $name.'@account-role.example.test';
    $id = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        VALUES (?, ?, 'Role test', ?, 'en', CASE WHEN ? THEN statement_timestamp() END) RETURNING id
        SQL, [$email, $email, password_hash('test account role password', PASSWORD_ARGON2ID), $verified ? 'true' : 'false']);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'participant')", [$id]);

    return $id;
}

function roleLogin(KernelBrowser $client, string $name): string
{
    $client->getCookieJar()->clear();
    $base = 'https://api.eventhub.example.test/api';
    $client->request('GET', $base.'/csrf');
    $token = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
    $client->request('POST', $base.'/identity/session', server: [
        'HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $token, 'CONTENT_TYPE' => 'application/json',
    ], content: json_encode(['email' => $name.'@account-role.example.test', 'password' => 'test account role password'], JSON_THROW_ON_ERROR));
    expect($client->getResponse()->getStatusCode())->toBe(200);

    return json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['csrf']['token'];
}

function roleRequest(KernelBrowser $client, string $method, string $id, string $role, string $csrf, string $content = ''): Response
{
    $client->request($method, "https://api.eventhub.example.test/api/identity/accounts/$id/roles/$role", server: [
        'HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $csrf, 'HTTP_X_REQUEST_ID' => 'test-role-request',
    ], content: $content);

    return $client->getResponse();
}

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    if ($db->createSchemaManager()->tablesExist(['operations_audit'])) {
        $db->executeStatement("DELETE FROM operations_audit WHERE target_id IN (
            SELECT id FROM identity_account WHERE email_key LIKE '%@account-role.example.test')");
    }
    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id IN (
        SELECT id FROM identity_account WHERE email_key LIKE '%@account-role.example.test')");
    $db->executeStatement("DELETE FROM identity_account WHERE email_key LIKE '%@account-role.example.test'");
    $db->executeStatement("DELETE FROM api_rate_limit WHERE bucket_key LIKE 'identity-login-%'");
});

it('records only effective role changes and revokes authority in an existing session', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $admin = roleAccount($db, 'admin');
    $target = roleAccount($db, 'target');
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$admin]);
    $csrf = roleLogin($client, 'admin');
    $adminCookie = $client->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test');
    foreach (['admin', 'organizer'] as $role) {
        for ($i = 0; $i < 2; ++$i) {
            $response = roleRequest($client, 'PUT', $target, $role, $csrf);
            expect($response->getStatusCode())->toBe(204)
                ->and($response->getContent())->toBe('')
                ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
                ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
        }
    }
    $targetCsrf = roleLogin($client, 'target');
    $targetCookie = $client->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test');
    $client->getCookieJar()->set($adminCookie);
    foreach (['admin', 'organizer'] as $role) {
        expect(roleRequest($client, 'DELETE', $target, $role, $csrf)->getStatusCode())->toBe(204)
            ->and(roleRequest($client, 'DELETE', $target, $role, $csrf)->getStatusCode())->toBe(204);
    }
    $client->getCookieJar()->set($targetCookie);
    expect(roleRequest($client, 'PUT', $admin, 'organizer', $targetCsrf)->getStatusCode())->toBe(403);
    $client->request('GET', 'https://api.eventhub.example.test/api/identity/session');
    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['account']['roles'])->toBe(['participant']);
    expect($db->fetchAllAssociative('SELECT actor_account_id, action, subject, result, request_id FROM operations_audit WHERE target_id = ? ORDER BY id', [$target]))
        ->toBe([
            ['actor_account_id' => $admin, 'action' => 'identity.role.grant', 'subject' => 'admin', 'result' => 'applied', 'request_id' => 'test-role-request'],
            ['actor_account_id' => $admin, 'action' => 'identity.role.grant', 'subject' => 'organizer', 'result' => 'applied', 'request_id' => 'test-role-request'],
            ['actor_account_id' => $admin, 'action' => 'identity.role.revoke', 'subject' => 'admin', 'result' => 'applied', 'request_id' => 'test-role-request'],
            ['actor_account_id' => $admin, 'action' => 'identity.role.revoke', 'subject' => 'organizer', 'result' => 'applied', 'request_id' => 'test-role-request'],
        ]);
});

it('rejects self-elevation, non-admin employees, missing CSRF and ineligible grants', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $admin = roleAccount($db, 'admin');
    $participant = roleAccount($db, 'employee');
    $unverified = roleAccount($db, 'unverified', false);
    $inactive = roleAccount($db, 'inactive');
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin'), (?, 'organizer')", [$admin, $inactive]);
    $db->executeStatement('UPDATE identity_account SET employee = TRUE WHERE id = ?', [$participant]);
    $db->executeStatement('UPDATE identity_account SET active = FALSE WHERE id = ?', [$inactive]);

    $csrf = roleLogin($client, 'employee');
    foreach (['admin', 'organizer'] as $role) {
        expect(roleRequest($client, 'PUT', $participant, $role, $csrf)->getStatusCode())->toBe(403);
    }
    $csrf = roleLogin($client, 'admin');
    expect(roleRequest($client, 'PUT', $participant, 'organizer', 'invalid')->getStatusCode())->toBe(403)
        ->and(roleRequest($client, 'PUT', $admin, 'organizer', $csrf)->getStatusCode())->toBe(403)
        ->and(roleRequest($client, 'PUT', $admin, 'admin', $csrf)->getStatusCode())->toBe(204)
        ->and(roleRequest($client, 'PUT', $participant, 'organizer', $csrf, 'unexpected body')->getStatusCode())->toBe(400)
        ->and(roleRequest($client, 'PUT', $participant, 'employee', $csrf)->getStatusCode())->toBe(404);
    foreach ([$unverified, $inactive] as $id) {
        foreach (['admin', 'organizer'] as $role) {
            $response = roleRequest($client, 'PUT', $id, $role, $csrf);
            expect($response->getStatusCode())->toBe(409)
                ->and(json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('ACCOUNT_NOT_ELIGIBLE');
        }
    }
    $missing = roleRequest($client, 'PUT', '00000000-0000-0000-0000-000000000000', 'admin', $csrf);
    expect($missing->getStatusCode())->toBe(404)
        ->and(json_decode($missing->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('ACCOUNT_NOT_FOUND');
    expect(roleRequest($client, 'DELETE', $inactive, 'organizer', $csrf)->getStatusCode())->toBe(204);
    expect($db->fetchFirstColumn('SELECT action FROM operations_audit WHERE target_id IN (?, ?, ?, ?) ORDER BY id', [$admin, $participant, $unverified, $inactive]))
        ->toBe(['identity.role.revoke']);
});

it('rolls back the grant when its audit cannot be committed', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $admin = roleAccount($db, 'admin');
    $target = roleAccount($db, 'target');
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$admin]);
    $csrf = roleLogin($client, 'admin');
    $db->executeStatement("ALTER TABLE operations_audit ADD CONSTRAINT test_reject_grant CHECK (action <> 'identity.role.grant')");
    try {
        $response = roleRequest($client, 'PUT', $target, 'organizer', $csrf);
        expect($response->getStatusCode())->toBe(500)
            ->and($response->getContent())->not->toContain('test_reject_grant')
            ->and($db->fetchFirstColumn('SELECT role FROM identity_account_role WHERE account_id = ?', [$target]))->toBe(['participant'])
            ->and($db->fetchOne('SELECT count(*) FROM operations_audit WHERE target_id = ?', [$target]))->toBe(0);
    } finally {
        $db->executeStatement('ALTER TABLE operations_audit DROP CONSTRAINT test_reject_grant');
    }
});

it('checks the acting administrator again after waiting for a concurrent revoke', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $admin = roleAccount($db, 'admin');
    $target = roleAccount($db, 'target');
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$admin]);
    $csrf = roleLogin($client, 'admin');
    $cookie = $client->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test');
    $input = new InputStream();
    $worker = new Process([PHP_BINARY, 'tests/Support/identity-session-probe.php'], dirname(__DIR__, 2), input: $input, timeout: 10);
    try {
        $worker->start();
        expect($worker->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, '"pid"')))->toBeTrue();
        $pid = json_decode(explode("\n", $worker->getOutput())[0], true, flags: JSON_THROW_ON_ERROR)['pid'];
        $db->beginTransaction();
        $db->fetchOne('SELECT id FROM identity_account WHERE id = ? FOR UPDATE', [$admin]);
        $db->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role = 'admin'", [$admin]);
        $input->write(json_encode([
            'method' => 'PUT', 'path' => "accounts/$target/roles/organizer", 'session' => $cookie->getValue(), 'csrf' => $csrf,
        ], JSON_THROW_ON_ERROR)."\n");
        $input->close();
        $deadline = hrtime(true) + 1_500_000_000;
        do {
            $running = $worker->isRunning();
            $waiting = $db->fetchOne("SELECT EXISTS (SELECT FROM pg_locks WHERE pid = ? AND locktype IN ('transactionid', 'tuple') AND NOT granted)", [$pid]);
            if (true !== $waiting) {
                usleep(5000);
            }
        } while (true !== $waiting && $running && hrtime(true) < $deadline);
        expect($waiting)->toBeTrue();
        $db->commit();
        expect($worker->wait())->toBe(0)
            ->and(json_decode(explode("\n", $worker->getOutput())[1], true, flags: JSON_THROW_ON_ERROR))->toBe(403)
            ->and($db->fetchFirstColumn('SELECT role FROM identity_account_role WHERE account_id = ?', [$target]))->toBe(['participant'])
            ->and($db->fetchOne('SELECT count(*) FROM operations_audit WHERE target_id = ?', [$target]))->toBe(0);
    } finally {
        if ($db->isTransactionActive()) {
            $db->rollBack();
        }
        $input->close();
        $worker->stop();
        $db->executeStatement('DELETE FROM sessions WHERE sess_id = ?', [$cookie->getValue()]);
    }
});
