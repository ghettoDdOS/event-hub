<?php

declare(strict_types=1);

use App\Module\Notification\Service\ProofKeys;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

function registrationClient(string $keyId = 'current'): KernelBrowser
{
    $client = test()->createClient();
    $client->disableReboot();
    test()->getContainer()->set(ProofKeys::class, new ProofKeys($keyId, ['current' => base64_encode(str_repeat('k', 32))]));

    return $client;
}

/** @param array<string, mixed>|string $body */
function submitRegistration(KernelBrowser $client, array|string $body): Response
{
    return submitIdentityProofRequest($client, 'registrations', $body);
}

/** @param array<string, mixed>|string $body */
function submitIdentityProofRequest(KernelBrowser $client, string $path, array|string $body): Response
{
    $base = 'https://api.eventhub.example.test';
    $client->request('GET', $base.'/api/csrf');
    $token = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
    $client->request('POST', $base.'/api/identity/'.$path, server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ORIGIN' => 'https://eventhub.example.test',
        'HTTP_X_CSRF_TOKEN' => $token,
    ], content: is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));

    return $client->getResponse();
}

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement("DELETE FROM background_outbox WHERE message_type='notification.send' AND reference_id IN (
        SELECT id FROM notification_delivery WHERE recipient LIKE '%@registration.example.test')");
    $db->executeStatement("DELETE FROM notification_delivery WHERE recipient LIKE '%@registration.example.test'");
    foreach (['identity_account_role', 'identity_proof'] as $table) {
        $db->executeStatement("DELETE FROM $table WHERE account_id IN (
            SELECT id FROM identity_account WHERE email_key LIKE '%@registration.example.test')");
    }
    $db->executeStatement("DELETE FROM identity_account WHERE email_key LIKE '%@registration.example.test'");
    $db->executeStatement("DELETE FROM api_rate_limit WHERE bucket_key LIKE 'identity-registration-%'
        OR bucket_key LIKE 'identity-verify-%' OR bucket_key LIKE 'identity-resend-%'");
});

it('sets the mailbox owner password only on POST without signing in or adding roles', function (): void {
    $client = registrationClient();
    $email = 'verify@registration.example.test';
    $initial = 'registration password';
    $chosen = ' mailbox owner password ';
    expect(submitRegistration($client, ['name' => 'Participant', 'email' => $email, 'password' => $initial, 'locale' => 'en'])->getStatusCode())->toBe(202);
    $db = self::getContainer()->get(Connection::class);
    $delivery = $db->fetchAssociative("SELECT p.id, p.expires_at, n.cause, n.kind, encode(n.proof_ciphertext, 'hex') AS encrypted
        FROM identity_account a JOIN identity_proof p ON p.account_id = a.id
        JOIN notification_delivery n ON n.cause = 'identity-proof:' || p.id::text WHERE a.email_key = ?", [$email]);
    $link = self::getContainer()->get(ProofKeys::class)->open('current', hex2bin($delivery['encrypted']),
        App\Module\Notification\Service\NotificationQueue::proofContext($delivery['cause'], $email, $delivery['kind'], new DateTimeImmutable($delivery['expires_at'])));
    parse_str(parse_url($link, PHP_URL_FRAGMENT), $parameters);

    $client->request('GET', 'https://api.eventhub.example.test/api/identity/email-verifications');
    expect($client->getResponse()->getStatusCode())->toBe(405)
        ->and($db->fetchOne('SELECT consumed_at FROM identity_proof WHERE id = ?', [$delivery['id']]))->toBeNull();
    $client->request('POST', 'https://api.eventhub.example.test/api/identity/email-verifications', server: [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'https://eventhub.example.test',
    ], content: json_encode(['proof' => $parameters['proof'], 'password' => $chosen], JSON_THROW_ON_ERROR));
    expect($client->getResponse()->getStatusCode())->toBe(403)
        ->and($db->fetchOne('SELECT consumed_at FROM identity_proof WHERE id = ?', [$delivery['id']]))->toBeNull();
    expect(submitIdentityProofRequest($client, 'email-verifications', ['proof' => $parameters['proof']])->getStatusCode())->toBe(422)
        ->and($db->fetchOne('SELECT consumed_at FROM identity_proof WHERE id = ?', [$delivery['id']]))->toBeNull();
    $response = submitIdentityProofRequest($client, 'email-verifications', ['proof' => $parameters['proof'], 'password' => $chosen]);

    expect($response->getStatusCode())->toBe(204)
        ->and($response->getContent())->toBe('')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
    $account = $db->fetchAssociative('SELECT id, password_hash, email_verified_at, credential_version FROM identity_account WHERE email_key = ?', [$email]);
    expect($account['email_verified_at'])->not->toBeNull()
        ->and($account['credential_version'])->toBe(2)
        ->and(password_verify($chosen, $account['password_hash']))->toBeTrue()
        ->and(password_verify($initial, $account['password_hash']))->toBeFalse()
        ->and($db->fetchOne('SELECT consumed_at FROM identity_proof WHERE id = ?', [$delivery['id']]))->not->toBeNull()
        ->and($db->fetchFirstColumn('SELECT role FROM identity_account_role WHERE account_id = ?', [$account['id']]))->toBe(['participant']);
    $replay = submitIdentityProofRequest($client, 'email-verifications', ['proof' => $parameters['proof'], 'password' => 'another password']);
    expect($replay->getStatusCode())->toBe(422)
        ->and(json_decode($replay->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('INVALID_PROOF')
        ->and($db->fetchOne('SELECT password_hash FROM identity_account WHERE id = ?', [$account['id']]))->toBe($account['password_hash']);
});

it('rejects unusable verification proofs without disclosing why or mutating the account', function (): void {
    $client = registrationClient();
    $db = self::getContainer()->get(Connection::class);
    $id = $db->fetchOne("INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale)
        VALUES ('unusable@registration.example.test', 'unusable@registration.example.test', 'Participant', 'unchanged', 'en') RETURNING id");
    foreach (['expired', 'wrong-purpose', 'unknown'] as $kind) {
        $proof = rtrim(strtr(base64_encode(hash('sha256', $kind, true)), '+/', '-_'), '=');
        if ('unknown' !== $kind) {
            $db->executeStatement("INSERT INTO identity_proof (account_id, purpose, digest, created_at, expires_at)
                VALUES (?, ?, decode(?, 'hex'), statement_timestamp() - interval '10 minutes',
                    statement_timestamp() + make_interval(secs => ?))",
                [$id, 'wrong-purpose' === $kind ? 'reset_password' : 'verify_email', hash('sha256', $proof), 'expired' === $kind ? -1 : 60]);
        }
        $response = submitIdentityProofRequest($client, 'email-verifications', ['proof' => $proof, 'password' => 'mailbox owner password']);
        expect($response->getStatusCode())->toBe(422)
            ->and($response->getContent())->not->toContain($proof)
            ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
        $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        unset($problem['requestId']);
        expect($problem)->toMatchArray(['status' => 422, 'code' => 'INVALID_PROOF'])->not->toHaveKey('errors');
        $firstProblem ??= $problem;
        expect($problem)->toBe($firstProblem);
    }
    expect($db->fetchAssociative('SELECT email_verified_at, password_hash, credential_version FROM identity_account WHERE id = ?', [$id]))
        ->toBe(['email_verified_at' => null, 'password_hash' => 'unchanged', 'credential_version' => 1])
        ->and($db->fetchOne('SELECT count(*) FROM identity_proof WHERE account_id = ? AND consumed_at IS NOT NULL', [$id]))->toBe(0);
});

it('rolls back proof consumption when the account update fails', function (): void {
    $client = registrationClient();
    $db = self::getContainer()->get(Connection::class);
    $id = $db->fetchOne("INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale)
        VALUES ('verify-rollback@registration.example.test', 'verify-rollback@registration.example.test', 'Participant', 'unchanged', 'en') RETURNING id");
    $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $db->executeStatement("INSERT INTO identity_proof (account_id, purpose, digest, expires_at)
        VALUES (?, 'verify_email', decode(?, 'hex'), statement_timestamp() + interval '1 minute')", [$id, hash('sha256', $secret)]);
    $db->executeStatement("ALTER TABLE identity_account ADD CONSTRAINT test_verify_failure
        CHECK (email_key <> 'verify-rollback@registration.example.test' OR email_verified_at IS NULL)");
    $input = ['proof' => $secret, 'password' => 'mailbox owner password'];
    try {
        $response = submitIdentityProofRequest($client, 'email-verifications', $input);
        expect($response->getStatusCode())->toBe(500)
            ->and($response->getContent())->not->toContain($secret, $input['password'], 'test_verify_failure');
        expect($db->fetchOne('SELECT consumed_at FROM identity_proof WHERE account_id = ?', [$id]))->toBeNull()
            ->and($db->fetchAssociative('SELECT email_verified_at, password_hash, credential_version FROM identity_account WHERE id = ?', [$id]))
            ->toBe(['email_verified_at' => null, 'password_hash' => 'unchanged', 'credential_version' => 1]);
    } finally {
        $db->executeStatement('ALTER TABLE identity_account DROP CONSTRAINT test_verify_failure');
    }
    expect(submitIdentityProofRequest($client, 'email-verifications', $input)->getStatusCode())->toBe(204);
});

it('durably accepts bounded resends in an SMTP outage without enumerating accounts', function (): void {
    $client = registrationClient();
    $http = HttpClient::create(['timeout' => 3, 'max_duration' => 5]);
    $proxy = 'http://toxiproxy:8474/proxies/smtp';
    $email = 'OriginalCase@registration.example.test';
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement("INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        VALUES ('verified@registration.example.test', 'verified@registration.example.test', 'Verified', 'fixture', 'en', statement_timestamp())");
    try {
        $http->request('POST', $proxy, ['json' => ['enabled' => false]])->getContent();
        expect(submitRegistration($client, ['name' => 'Participant', 'email' => $email, 'password' => 'example password', 'locale' => 'en'])->getStatusCode())->toBe(202);
        foreach ([$email, strtolower($email), strtoupper($email), $email, 'unknown@registration.example.test', 'verified@registration.example.test'] as $input) {
            $response = submitIdentityProofRequest($client, 'email-verification-requests', ['email' => $input, 'locale' => 'ru']);
            expect($response->getStatusCode())->toBe(202)
                ->and($response->getContent())->toBe('')
                ->and($response->headers->getCookies())->toBe([])
                ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
                ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
        }
        $deliveries = $db->fetchAllAssociative(<<<'SQL'
            SELECT n.recipient, n.locale, n.stage, n.template_version, n.body, p.consumed_at
            FROM identity_account a JOIN identity_proof p ON p.account_id = a.id
            JOIN notification_delivery n ON n.cause = 'identity-proof:' || p.id::text
            JOIN background_outbox o ON o.reference_id = n.id AND o.message_type = 'notification.send'
            WHERE a.email_key LIKE '%@registration.example.test'
            ORDER BY p.created_at
            SQL);
        expect($deliveries)->toHaveCount(4)
            ->and(array_column($deliveries, 'locale'))->toBe(['en', 'ru', 'ru', 'ru'])
            ->and(array_unique(array_column($deliveries, 'recipient')))->toBe([$email])
            ->and(array_unique(array_column($deliveries, 'stage')))->toBe(['pending'])
            ->and(array_unique(array_column($deliveries, 'template_version')))->toBe([2])
            ->and(array_column($deliveries, 'consumed_at'))->toBe([null, null, null, null])
            ->and($deliveries[0]['body'])->toContain('choose a new password')
            ->and($deliveries[1]['body'])->toContain('задайте новый пароль');
        expect($db->fetchOne('SELECT email_verified_at FROM identity_account WHERE email_key = ?', [strtolower($email)]))->toBeNull();
    } finally {
        $http->request('POST', $proxy, ['json' => ['enabled' => true]])->getContent();
    }
});

it('commits at most one confirmation per account and checks expiry after a lock wait', function (string $scenario): void {
    registrationClient();
    $db = self::getContainer()->get(Connection::class);
    $account = $db->fetchOne("INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale)
        VALUES ('verify-race@registration.example.test', 'verify-race@registration.example.test', 'Participant', 'unchanged', 'en') RETURNING id");
    $proofs = [];
    for ($index = 0; $index < ('distinct proofs' === $scenario ? 2 : 1); ++$index) {
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $proofs[] = $secret;
        $db->executeStatement("INSERT INTO identity_proof (account_id, purpose, digest, expires_at)
            VALUES (?, 'verify_email', decode(?, 'hex'), statement_timestamp() + interval '30 seconds')", [$account, hash('sha256', $secret)]);
    }

    $workers = [];
    $inputs = [];
    $pids = [];
    $workerCount = 'expires during wait' === $scenario ? 1 : 2;
    try {
        for ($index = 0; $index < $workerCount; ++$index) {
            $input = $inputs[] = new InputStream();
            $worker = $workers[] = new Process([PHP_BINARY, 'tests/Support/verification-probe.php'], dirname(__DIR__, 2), input: $input, timeout: 10);
            $worker->start();
            expect($worker->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, '"pid"')))->toBeTrue();
            $pids[] = json_decode(explode("\n", $worker->getOutput())[0], true, flags: JSON_THROW_ON_ERROR)['pid'];
        }
        $db->beginTransaction();
        $db->fetchOne('SELECT id FROM identity_account WHERE id = ? FOR UPDATE', [$account]);
        foreach ($inputs as $index => $input) {
            $input->write(json_encode(['proof' => $proofs[$index] ?? $proofs[0], 'password' => "owner password $index"], JSON_THROW_ON_ERROR)."\n");
            $input->close();
        }
        $deadline = hrtime(true) + 1_500_000_000;
        do {
            foreach ($workers as $worker) {
                $worker->isRunning();
            }
            $waiting = $db->fetchOne("SELECT count(DISTINCT pid) FROM pg_locks
                WHERE pid IN (?, ?) AND locktype IN ('transactionid', 'tuple') AND NOT granted", [$pids[0], $pids[1] ?? $pids[0]]);
            if ($workerCount !== $waiting) {
                usleep(5000);
            }
        } while ($workerCount !== $waiting && hrtime(true) < $deadline);
        expect($waiting)->toBe($workerCount);
        if ('expires during wait' === $scenario) {
            $db->executeStatement("UPDATE identity_proof SET expires_at = statement_timestamp() + interval '50 milliseconds' WHERE account_id = ?", [$account]);
            $db->executeQuery('SELECT pg_sleep(0.075)');
            expect($db->fetchOne('SELECT expires_at < clock_timestamp() FROM identity_proof WHERE account_id = ?', [$account]))->toBeTrue();
        }
        $db->commit();

        $results = [];
        foreach ($workers as $worker) {
            expect($worker->wait())->toBe(0);
            $results[] = json_decode(explode("\n", $worker->getOutput())[1], true, flags: JSON_THROW_ON_ERROR);
        }
        $current = $db->fetchAssociative('SELECT email_verified_at, password_hash, credential_version FROM identity_account WHERE id = ?', [$account]);
        $consumed = $db->fetchOne('SELECT count(*) FROM identity_proof WHERE account_id = ? AND consumed_at IS NOT NULL', [$account]);
        if ('expires during wait' === $scenario) {
            expect($results)->toBe([[422, 'INVALID_PROOF']])
                ->and($current)->toBe(['email_verified_at' => null, 'password_hash' => 'unchanged', 'credential_version' => 1])
                ->and($consumed)->toBe(0);
        } else {
            $winner = array_search([204, null], $results, true);
            expect($winner)->not->toBeFalse()
                ->and($results[1 - $winner])->toBe([422, 'INVALID_PROOF'])
                ->and($current['email_verified_at'])->not->toBeNull()
                ->and($current['credential_version'])->toBe(2)
                ->and(password_verify("owner password $winner", $current['password_hash']))->toBeTrue()
                ->and($consumed)->toBe(1);
        }
    } finally {
        if ($db->isTransactionActive()) {
            $db->rollBack();
        }
        foreach ($inputs as $input) {
            $input->close();
        }
        foreach ($workers as $worker) {
            $worker->stop();
        }
    }
})->with(['same proof', 'distinct proofs', 'expires during wait']);

it('registers only an unconfirmed participant and commits one localized encrypted delivery', function (string $locale, string $subject): void {
    $client = registrationClient();
    $password = ' '.str_repeat("\u{1F680}", 30).'A ';
    $input = ['name' => 'Participant', 'email' => "Имя+$locale@registration.example.test", 'password' => $password, 'locale' => $locale];
    $created = submitRegistration($client, $input);
    expect($created->getStatusCode())->toBe(202)
        ->and($created->getContent())->toBe('')
        ->and($created->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($created->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and($created->headers->getCookies())->toBe([]);

    $duplicate = submitRegistration($client, array_replace($input, [
        'email' => 'имя+'.strtoupper($locale).'@REGISTRATION.EXAMPLE.TEST',
        'name' => 'Other name',
        'password' => 'different password',
    ]));
    expect($duplicate->getStatusCode())->toBe($created->getStatusCode())
        ->and($duplicate->getContent())->toBe($created->getContent())
        ->and($duplicate->headers->getCookies())->toBe([]);

    $db = self::getContainer()->get(Connection::class);
    $account = $db->fetchAssociative('SELECT id, display_name, delivery_email, password_hash, employee, email_verified_at
        FROM identity_account WHERE email_key = ?', ["имя+$locale@registration.example.test"]);
    expect($account)->toMatchArray([
        'display_name' => 'Participant',
        'delivery_email' => "Имя+$locale@registration.example.test",
        'employee' => false,
        'email_verified_at' => null,
    ]);
    expect(password_verify($password, $account['password_hash']))->toBeTrue()
        ->and(password_verify(rtrim($password), $account['password_hash']))->toBeFalse()
        ->and($db->fetchFirstColumn('SELECT role FROM identity_account_role WHERE account_id = ?', [$account['id']]))->toBe(['participant']);
    $proofs = $db->fetchAllAssociative("SELECT purpose, encode(digest, 'hex') AS digest, expires_at,
        extract(epoch FROM expires_at - created_at)::int AS lifetime FROM identity_proof WHERE account_id = ?", [$account['id']]);
    $deliveries = $db->fetchAllAssociative("SELECT id, cause, kind, locale, subject, body, proof_key_id, encode(proof_ciphertext, 'hex') AS encrypted
        FROM notification_delivery WHERE recipient = ?", [$account['delivery_email']]);
    expect($proofs)->toHaveCount(1)->and($proofs[0])->toMatchArray(['purpose' => 'verify_email', 'lifetime' => 86400])
        ->and($deliveries)->toHaveCount(1)->and($deliveries[0])->toMatchArray(['locale' => $locale, 'subject' => $subject, 'proof_key_id' => 'current'])
        ->and($db->fetchOne("SELECT count(*) FROM background_outbox WHERE message_type='notification.send' AND reference_id = ?", [$deliveries[0]['id']]))->toBe(1);
    $delivery = $deliveries[0];
    $link = self::getContainer()->get(ProofKeys::class)->open('current', hex2bin($delivery['encrypted']),
        App\Module\Notification\Service\NotificationQueue::proofContext($delivery['cause'], $account['delivery_email'], $delivery['kind'], new DateTimeImmutable($proofs[0]['expires_at'])));
    expect($link)->toStartWith("https://eventhub.example.test/$locale/")
        ->and(parse_url($link, PHP_URL_QUERY))->toBeNull();
    parse_str(parse_url($link, PHP_URL_FRAGMENT), $parts);
    expect($parts['proof'])->toMatch('/\A[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]\z/')
        ->and(hash('sha256', $parts['proof']))->toBe($proofs[0]['digest'])
        ->and($delivery['body'])->not->toContain($parts['proof']);
})->with([
    ['en', 'Confirm your EventHub email address'],
    ['ru', 'Подтвердите адрес электронной почты EventHub'],
]);

it('rejects privilege fields and distinguishes malformed and oversized JSON', function (): void {
    $client = registrationClient();
    $input = ['name' => 'Participant', 'email' => 'privilege@registration.example.test', 'password' => 'example password', 'locale' => 'en'];
    foreach (['roles' => ['admin'], 'employee' => true] as $field => $value) {
        $response = submitRegistration($client, $input + [$field => $value]);
        expect($response->getStatusCode())->toBe(422)
            ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex')
            ->and(json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['errors'])->not->toBeEmpty();
    }
    expect(submitRegistration($client, '{')->getStatusCode())->toBe(400)
        ->and(submitRegistration($client, str_repeat(' ', 65537))->getStatusCode())->toBe(413);
    expect(self::getContainer()->get(Connection::class)->fetchOne("SELECT count(*) FROM identity_account WHERE email_key = 'privilege@registration.example.test'"))->toBe(0);
});

it('rolls back account, role and proof if the first encrypted delivery cannot be persisted', function (): void {
    $client = registrationClient();
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement("ALTER TABLE notification_delivery ADD CONSTRAINT test_registration_delivery_failure
        CHECK (recipient <> 'rollback@registration.example.test')");
    try {
        $response = submitRegistration($client, [
            'name' => 'Participant', 'email' => 'rollback@registration.example.test', 'password' => 'example password', 'locale' => 'en',
        ]);
        expect($response->getStatusCode())->toBe(500)
            ->and($response->getContent())->not->toContain('rollback@registration.example.test', 'example password', 'test_registration_delivery_failure');
    } finally {
        $db->executeStatement('ALTER TABLE notification_delivery DROP CONSTRAINT test_registration_delivery_failure');
    }
    expect($db->fetchOne("SELECT count(*) FROM identity_account WHERE email_key = 'rollback@registration.example.test'"))->toBe(0)
        ->and($db->fetchOne("SELECT count(*) FROM notification_delivery WHERE recipient = 'rollback@registration.example.test'"))->toBe(0);
});

it('reports a missing delivery key identically for an existing and a new address', function (): void {
    $client = registrationClient('');
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement("INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale)
        VALUES ('old@registration.example.test', 'old@registration.example.test', 'Existing', 'fixture-hash', 'en')");
    $input = ['name' => 'Participant', 'password' => 'example password', 'locale' => 'en'];
    $existing = submitRegistration($client, $input + ['email' => 'old@registration.example.test']);
    $response = submitRegistration($client, [
        ...$input, 'email' => 'new@registration.example.test',
    ]);
    expect($existing->getStatusCode())->toBe(500)->and($response->getStatusCode())->toBe(500)
        ->and($response->getContent())->not->toContain('new@registration.example.test', 'example password', 'key');
});

it('accepts both concurrent equivalent requests and commits one account and mail', function (): void {
    registrationClient();
    $db = self::getContainer()->get(Connection::class);
    $inputs = [new InputStream(), new InputStream()];
    $workers = [];
    $pids = [];
    try {
        foreach (['Race@registration.example.test', 'race@REGISTRATION.EXAMPLE.TEST'] as $index => $address) {
            $worker = $workers[] = new Process([PHP_BINARY, 'tests/Support/registration-probe.php', $address], dirname(__DIR__, 2), input: $inputs[$index], timeout: 10);
            $worker->start();
            expect($worker->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, '"pid"')))->toBeTrue();
            $pids[] = json_decode(explode("\n", $worker->getOutput())[0], true, flags: JSON_THROW_ON_ERROR)['pid'];
        }
        $db->beginTransaction();
        $db->executeStatement("INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale)
            VALUES ('race@registration.example.test', 'race@registration.example.test', 'Barrier', 'fixture-hash', 'ru')");
        foreach ($inputs as $input) {
            $input->write("start\n");
            $input->close();
        }
        $deadline = hrtime(true) + 1_500_000_000;
        do {
            foreach ($workers as $worker) {
                $worker->isRunning();
            }
            $waiting = $db->fetchOne("SELECT count(DISTINCT pid) FROM pg_locks WHERE pid IN (?, ?) AND locktype = 'transactionid' AND NOT granted", $pids);
            if (2 !== $waiting) {
                usleep(5000);
            }
        } while (2 !== $waiting && hrtime(true) < $deadline);
        expect($waiting)->toBe(2);
        $db->rollBack();

        foreach ($workers as $worker) {
            expect($worker->wait())->toBe(0)->and(json_decode(explode("\n", $worker->getOutput())[1], true, flags: JSON_THROW_ON_ERROR))->toBe([202, '']);
        }
        $account = $db->fetchOne("SELECT id FROM identity_account WHERE email_key = 'race@registration.example.test'");
        expect($account)->toBeString()
            ->and($db->fetchFirstColumn('SELECT role FROM identity_account_role WHERE account_id = ?', [$account]))->toBe(['participant'])
            ->and($db->fetchOne('SELECT count(*) FROM identity_proof WHERE account_id = ?', [$account]))->toBe(1)
            ->and($db->fetchOne("SELECT count(*) FROM notification_delivery WHERE lower(recipient) = 'race@registration.example.test'"))->toBe(1);
    } finally {
        if ($db->isTransactionActive()) {
            $db->rollBack();
        }
        foreach ($inputs as $input) {
            $input->close();
        }
        foreach ($workers as $worker) {
            $worker->stop();
        }
    }
});

it('limits canonical address attempts without revealing whether the account exists', function (): void {
    $client = registrationClient();
    $input = ['name' => 'Participant', 'email' => 'limited@registration.example.test', 'password' => 'example password', 'locale' => 'en'];
    for ($attempt = 0; $attempt < 5; ++$attempt) {
        expect(submitRegistration($client, $input)->getStatusCode())->toBe(202);
    }
    $response = submitRegistration($client, array_replace($input, ['email' => 'LIMITED@REGISTRATION.EXAMPLE.TEST']));
    expect($response->getStatusCode())->toBe(429)
        ->and((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and(json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'])->toBe('RATE_LIMITED');
});
