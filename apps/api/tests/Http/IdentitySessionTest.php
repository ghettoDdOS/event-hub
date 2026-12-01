<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/** @param array<string, string>|null $fields */
function identitySessionRequest(KernelBrowser $browser, string $method, ?string $csrf = null, ?array $fields = null, string $origin = 'https://eventhub.example.test'): Response
{
    $browser->request($method, 'https://api.eventhub.example.test/api/identity/session', server: [
        'HTTP_ORIGIN' => $origin,
        ...null === $csrf ? [] : ['HTTP_X_CSRF_TOKEN' => $csrf],
        ...null === $fields ? [] : ['CONTENT_TYPE' => 'application/json'],
    ], content: null === $fields ? null : json_encode($fields, JSON_THROW_ON_ERROR));

    return $browser->getResponse();
}

function identityBrowserCsrf(KernelBrowser $browser): string
{
    $browser->request('GET', 'https://api.eventhub.example.test/api/csrf');

    return json_decode($browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
}

function identityLoginFixture(Connection $db, string $local, string $password, bool $active = true): string
{
    $address = $local.'@identity-session.example.test';
    $id = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, active)
        VALUES (?, ?, 'Participant', ?, 'en', CAST(? AS boolean)) RETURNING id
        SQL, [$address, $address, password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1]), $active ? 'true' : 'false']);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'participant')", [$id]);

    return $id;
}

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement("DELETE FROM identity_proof WHERE account_id IN (
        SELECT id FROM identity_account WHERE email_key LIKE '%@identity-session.example.test')");
    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id IN (
        SELECT id FROM identity_account WHERE email_key LIKE '%@identity-session.example.test')");
    $db->executeStatement("DELETE FROM identity_account WHERE email_key LIKE '%@identity-session.example.test'");
    $db->executeStatement("DELETE FROM api_rate_limit WHERE bucket_key LIKE 'identity-login-%'
        OR bucket_key LIKE 'identity-verify-%'");
});

it('rotates the session and CSRF on every login and invalidates both on logout', function (): void {
    $browser = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $password = ' exact space-sensitive password ';
    $id = identityLoginFixture($db, 'rotation', $password);
    $input = ['email' => ' ROTATION@IDENTITY-SESSION.EXAMPLE.TEST ', 'password' => $password];
    $guestToken = identityBrowserCsrf($browser);
    $jar = $browser->getCookieJar();
    $guest = $jar->get('eventhub_session', '/', 'eventhub.example.test');
    $login = identitySessionRequest($browser, 'POST', $guestToken, $input);
    expect($login->getStatusCode())->toBe(200)
        ->and($login->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($login->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and($login->headers->getCookies())->toHaveCount(1);
    $cookie = $login->headers->getCookies()[0];
    expect($cookie->getValue())->not->toBe($guest->getValue())
        ->and($cookie->getDomain())->toBe('eventhub.example.test')
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($db->fetchOne('SELECT sess_id FROM sessions WHERE sess_id = ?', [$guest->getValue()]))->toBeFalse();
    $first = $jar->get('eventhub_session', '/', 'eventhub.example.test');
    $body = json_decode($login->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($body['account'])->toEqual([
        'accountId' => $id, 'name' => 'Participant', 'emailVerified' => false, 'roles' => ['participant'], 'employee' => false,
    ])->and($body['email'])->toBe('rotation@identity-session.example.test');
    $csrf = $body['csrf']['token'];

    $jar->set($guest);
    expect(identitySessionRequest($browser, 'GET')->getStatusCode())->toBe(401);
    $jar->set($first);
    expect(identitySessionRequest($browser, 'DELETE', $guestToken)->getStatusCode())->toBe(403);
    expect(identitySessionRequest($browser, 'DELETE', $csrf, origin: 'https://cms.example.test')->getStatusCode())->toBe(403);
    $current = identitySessionRequest($browser, 'GET');
    expect($current->getStatusCode())->toBe(200)
        ->and(json_decode($current->getContent(), true, flags: JSON_THROW_ON_ERROR)['email'])->toBe($body['email']);

    $secondLogin = identitySessionRequest($browser, 'POST', $csrf, $input);
    expect($secondLogin->getStatusCode())->toBe(200);
    $second = $jar->get('eventhub_session', '/', 'eventhub.example.test');
    expect($second->getValue())->not->toBe($first->getValue());
    expect(identitySessionRequest($browser, 'DELETE', $csrf)->getStatusCode())->toBe(403);
    $secondCsrf = json_decode($secondLogin->getContent(), true, flags: JSON_THROW_ON_ERROR)['csrf']['token'];
    $logout = identitySessionRequest($browser, 'DELETE', $secondCsrf);
    expect($logout->getStatusCode())->toBe(204)
        ->and($logout->getContent())->toBe('')
        ->and($logout->headers->getCookies())->toHaveCount(1);
    $expired = $logout->headers->getCookies()[0];
    expect($expired->getExpiresTime())->toBeLessThan(time())
        ->and($expired->getDomain())->toBe('eventhub.example.test')
        ->and($expired->getPath())->toBe('/')
        ->and($expired->isSecure())->toBeTrue()
        ->and($expired->isHttpOnly())->toBeTrue()
        ->and($expired->getSameSite())->toBe('lax')
        ->and($db->fetchOne('SELECT sess_id FROM sessions WHERE sess_id = ?', [$second->getValue()]))->toBeFalse();
    $jar->set($second);
    $denied = identitySessionRequest($browser, 'GET');
    expect($denied->getStatusCode())->toBe(401)
        ->and(json_decode($denied->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('AUTHENTICATION_REQUIRED');
});

it('rechecks roles and account eligibility from PostgreSQL rather than trusting session data', function (string $field): void {
    $browser = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $password = 'test session password';
    $id = identityLoginFixture($db, $field, $password);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'organizer')", [$id]);
    $csrf = identityBrowserCsrf($browser);
    $login = identitySessionRequest($browser, 'POST', $csrf, ['email' => "$field@identity-session.example.test", 'password' => $password]);
    expect($login->getStatusCode())->toBe(200)
        ->and(json_decode($login->getContent(), true, flags: JSON_THROW_ON_ERROR)['account']['roles'])->toContain('organizer');
    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role = 'organizer'", [$id]);
    $db->executeStatement('UPDATE identity_account SET employee = TRUE, email_verified_at = statement_timestamp() WHERE id = ?', [$id]);
    $response = identitySessionRequest($browser, 'GET');
    expect($response->getStatusCode())->toBe(200)
        ->and(json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['account'])->toMatchArray([
            'roles' => ['participant'], 'employee' => true, 'emailVerified' => true,
        ]);

    $change = 'inactive' === $field ? 'active = FALSE' : 'credential_version = credential_version + 1';
    $db->executeStatement("UPDATE identity_account SET $change WHERE id = ?", [$id]);
    expect(identitySessionRequest($browser, 'GET')->getStatusCode())->toBe(401);
})->with(['inactive', 'version']);

it('requires trusted origin and CSRF before login and hides credential failure reasons', function (): void {
    $browser = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $password = 'test session password';
    identityLoginFixture($db, 'active', $password);
    identityLoginFixture($db, 'disabled', $password, false);
    $csrf = identityBrowserCsrf($browser);
    $active = 'active@identity-session.example.test';
    expect(identitySessionRequest($browser, 'POST', $csrf, ['email' => $active, 'password' => $password], 'https://cms.example.test')->getStatusCode())->toBe(403)
        ->and(identitySessionRequest($browser, 'POST', 'foreign', ['email' => $active, 'password' => $password])->getStatusCode())->toBe(403)
        ->and(identitySessionRequest($browser, 'GET')->getStatusCode())->toBe(401);

    foreach ([
        ['email' => $active, 'password' => 'incorrect'],
        ['email' => 'missing@identity-session.example.test', 'password' => $password],
        ['email' => 'disabled@identity-session.example.test', 'password' => $password],
    ] as $input) {
        $response = identitySessionRequest($browser, 'POST', $csrf, $input);
        expect($response->getStatusCode())->toBe(401)
            ->and($response->getContent())->not->toContain($input['email'], $input['password']);
        $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        unset($problem['requestId']);
        $first ??= $problem;
        expect($problem)->toBe($first)->toHaveKey('code', 'INVALID_CREDENTIALS');
    }
});

it('expires a guest session on logout even without an authenticated account', function (): void {
    $browser = self::createClient();
    $token = identityBrowserCsrf($browser);
    $cookie = $browser->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test');

    $response = identitySessionRequest($browser, 'DELETE', $token);
    expect($response->getStatusCode())->toBe(204)->and($response->headers->getCookies())->toHaveCount(1);
    expect($response->headers->getCookies()[0]->getExpiresTime())->toBeLessThan(time());
    $browser->getCookieJar()->set($cookie);
    expect(identitySessionRequest($browser, 'DELETE', $token)->getStatusCode())->toBe(403);
});

it('limits login across canonical equivalents and keeps malformed credentials out of the password check', function (): void {
    $browser = self::createClient();
    $csrf = identityBrowserCsrf($browser);
    $input = ['email' => 'limited@identity-session.example.test', 'password' => 'fixture password'];
    $invalid = identitySessionRequest($browser, 'POST', $csrf, $input + ['role' => 'admin']);
    expect($invalid->getStatusCode())->toBe(422)
        ->and(json_decode($invalid->getContent(), true, flags: JSON_THROW_ON_ERROR)['errors'])->toHaveKey('_request');
    for ($index = 0; $index < 5; ++$index) {
        expect(identitySessionRequest($browser, 'POST', $csrf, $input)->getStatusCode())->toBe(401);
    }
    $limit = identitySessionRequest($browser, 'POST', $csrf, ['email' => strtoupper($input['email']), 'password' => $input['password']]);
    expect($limit->getStatusCode())->toBe(429)
        ->and((int) $limit->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(json_decode($limit->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('RATE_LIMITED');
});

it('invalidates the initial password and its existing session when the mailbox owner confirms', function (): void {
    $browser = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $oldPassword = 'registration password';
    $newPassword = 'new mailbox owner password';
    $id = identityLoginFixture($db, 'activation', $oldPassword);
    $proof = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $db->executeStatement("INSERT INTO identity_proof (account_id, purpose, digest, expires_at)
        VALUES (?, 'verify_email', decode(?, 'hex'), statement_timestamp() + interval '1 minute')", [$id, hash('sha256', $proof)]);
    $csrf = identityBrowserCsrf($browser);
    $input = ['email' => 'activation@identity-session.example.test', 'password' => $oldPassword];
    $login = identitySessionRequest($browser, 'POST', $csrf, $input);
    expect($login->getStatusCode())->toBe(200);
    $token = json_decode($login->getContent(), true, flags: JSON_THROW_ON_ERROR)['csrf']['token'];
    $browser->request('POST', 'https://api.eventhub.example.test/api/identity/email-verifications', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ORIGIN' => 'https://eventhub.example.test',
        'HTTP_X_CSRF_TOKEN' => $token,
    ], content: json_encode(['proof' => $proof, 'password' => $newPassword], JSON_THROW_ON_ERROR));
    expect($browser->getResponse()->getStatusCode())->toBe(204)
        ->and(identitySessionRequest($browser, 'GET')->getStatusCode())->toBe(401)
        ->and(identitySessionRequest($browser, 'POST', $token, $input)->getStatusCode())->toBe(401);
    $owner = identitySessionRequest($browser, 'POST', $token, array_replace($input, ['password' => $newPassword]));
    expect($owner->getStatusCode())->toBe(200)
        ->and(json_decode($owner->getContent(), true, flags: JSON_THROW_ON_ERROR)['account'])->toMatchArray(['accountId' => $id, 'emailVerified' => true]);
});

it('releases the PostgreSQL session row before account I/O', function (string $method): void {
    $browser = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $password = 'test session lock password';
    identityLoginFixture($db, 'lock', $password);
    $loginFields = ['email' => 'lock@identity-session.example.test', 'password' => $password];
    $csrf = identityBrowserCsrf($browser);
    if ('GET' === $method) {
        $response = identitySessionRequest($browser, 'POST', $csrf, $loginFields);
        expect($response->getStatusCode())->toBe(200);
        $csrf = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['csrf']['token'];
    }
    $sid = $browser->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test')->getValue();
    $input = new InputStream();
    $worker = new Process([PHP_BINARY, 'tests/Support/identity-session-probe.php'], dirname(__DIR__, 2), input: $input, timeout: 10);
    try {
        $worker->start();
        expect($worker->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, '"pid"')))->toBeTrue();
        $pid = json_decode(explode("\n", $worker->getOutput())[0], true, flags: JSON_THROW_ON_ERROR)['pid'];
        $db->beginTransaction();
        $db->executeStatement('LOCK TABLE public.identity_account IN ACCESS EXCLUSIVE MODE');
        $input->write(json_encode(['method' => $method, 'session' => $sid, 'csrf' => $csrf, 'fields' => $loginFields], JSON_THROW_ON_ERROR)."\n");
        $input->close();
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            $running = $worker->isRunning();
            $waiting = $db->fetchOne("SELECT EXISTS (SELECT FROM pg_locks WHERE pid = ? AND relation = 'public.identity_account'::regclass AND NOT granted)", [$pid]);
            if (true !== $waiting) {
                usleep(5000);
            }
        } while (true !== $waiting && $running && hrtime(true) < $deadline);
        expect($waiting)->toBeTrue();
        expect($db->fetchOne('SELECT sess_id FROM sessions WHERE sess_id = ? FOR UPDATE NOWAIT', [$sid]))->toBe($sid);
        if ('POST' === $method) {
            // Model a logout that invalidates the browser session while credential lookup waits.
            $db->executeStatement('DELETE FROM sessions WHERE sess_id = ?', [$sid]);
        }
        $db->commit();

        expect($worker->wait())->toBe(0)
            ->and(json_decode(explode("\n", $worker->getOutput())[1], true, flags: JSON_THROW_ON_ERROR))->toBe('GET' === $method ? 200 : 403);
        if ('POST' === $method) {
            expect(identitySessionRequest($browser, 'GET')->getStatusCode())->toBe(401);
        }
    } finally {
        if ($db->isTransactionActive()) {
            $db->rollBack();
        }
        $input->close();
        $worker->stop();
        $db->executeStatement('DELETE FROM sessions WHERE sess_id = ?', [$sid]);
    }
})->with(['GET', 'POST']);
