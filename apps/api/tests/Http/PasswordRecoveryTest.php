<?php

declare(strict_types=1);

use App\Module\Notification\Service\NotificationQueue;
use App\Module\Notification\Service\ProofKeys;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/** @param array<string, mixed>|string $body */
function recoveryPost(KernelBrowser $client, string $path, array|string $body, string $origin = 'https://eventhub.example.test', bool $csrf = true): Response
{
    $base = 'https://api.eventhub.example.test';
    $client->request('GET', $base.'/api/csrf');
    $token = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
    $client->request('POST', $base.'/api/identity/'.$path, server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ORIGIN' => $origin,
        ...$csrf ? ['HTTP_X_CSRF_TOKEN' => $token] : [],
    ], content: is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));

    return $client->getResponse();
}

function recoveryAccount(Connection $db, string $name, bool $eligible = true, string $passwordHash = 'unchanged'): string
{
    $id = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        VALUES (?, ?, 'Participant', ?, 'en', CASE WHEN ? THEN statement_timestamp() END) RETURNING id
        SQL, [
        strtolower($name).'@password-recovery.example.test', $name.'@password-recovery.example.test', $passwordHash,
        $eligible ? 'true' : 'false',
    ]);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'participant')", [$id]);

    return $id;
}

function recoveryProof(Connection $db, string $id, string $purpose = 'reset_password', int $ttl = 60): string
{
    $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $db->executeStatement(<<<'SQL'
        INSERT INTO identity_proof (account_id, purpose, digest, created_at, expires_at)
        VALUES (?, ?, decode(?, 'hex'), statement_timestamp() - interval '10 minutes',
            statement_timestamp() + make_interval(secs => ?))
        SQL, [$id, $purpose, hash('sha256', $secret), $ttl]);

    return $secret;
}

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement("DELETE FROM background_outbox WHERE message_type = 'notification.send' AND reference_id IN (
        SELECT id FROM notification_delivery WHERE recipient LIKE '%@password-recovery.example.test')");
    $db->executeStatement("DELETE FROM notification_delivery WHERE recipient LIKE '%@password-recovery.example.test'");
    foreach (['identity_account_role', 'identity_proof'] as $table) {
        $db->executeStatement("DELETE FROM $table WHERE account_id IN (
            SELECT id FROM identity_account WHERE email_key LIKE '%@password-recovery.example.test')");
    }
    $db->executeStatement("DELETE FROM identity_account WHERE email_key LIKE '%@password-recovery.example.test'");
    $db->executeStatement("DELETE FROM api_rate_limit WHERE bucket_key LIKE 'identity-recovery-%'
        OR bucket_key LIKE 'identity-reset-%' OR bucket_key LIKE 'identity-login-%'");
});

it('returns the same accepted response and commits localized encrypted mail only for eligible unsuppressed addresses', function (): void {
    $client = self::createClient();
    $client->disableReboot();
    $keys = new ProofKeys('current', ['current' => base64_encode(str_repeat('k', 32))]);
    self::getContainer()->set(ProofKeys::class, $keys);
    $db = self::getContainer()->get(Connection::class);
    $id = recoveryAccount($db, 'OriginalCase');
    recoveryAccount($db, 'Unverified', false);
    $inactive = recoveryAccount($db, 'Inactive');
    $db->executeStatement('UPDATE identity_account SET active = FALSE WHERE id = ?', [$inactive]);
    $recipient = 'OriginalCase@password-recovery.example.test';

    foreach ([
        [$recipient, 'en'], [strtolower($recipient), 'ru'], [' '.strtoupper($recipient).' ', 'ru'], [$recipient, 'en'],
        ['unknown@password-recovery.example.test', 'en'], ['unverified@password-recovery.example.test', 'en'],
        ['inactive@password-recovery.example.test', 'ru'],
    ] as [$email, $locale]) {
        $response = recoveryPost($client, 'password-recovery-requests', ['email' => $email, 'locale' => $locale]);
        expect($response->getStatusCode())->toBe(202)
            ->and($response->getContent())->toBe('')
            ->and($response->headers->getCookies())->toBe([])
            ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
    }
    $deliveries = $db->fetchAllAssociative(<<<'SQL'
        SELECT p.account_id, p.purpose, p.expires_at, p.expires_at - p.created_at AS lifetime,
            encode(p.digest, 'hex') AS digest, n.cause, n.recipient, n.locale, n.kind, n.stage, n.subject, n.body,
            encode(n.proof_ciphertext, 'hex') AS encrypted, o.id IS NOT NULL AS queued
        FROM identity_proof p JOIN identity_account a ON a.id = p.account_id
        LEFT JOIN notification_delivery n ON n.cause = 'identity-proof:' || p.id::text
        LEFT JOIN background_outbox o ON o.reference_id = n.id AND o.message_type = 'notification.send'
        WHERE a.email_key LIKE '%@password-recovery.example.test'
        ORDER BY p.created_at
        SQL);
    expect($deliveries)->toHaveCount(3)
        ->and(array_column($deliveries, 'locale'))->toBe(['en', 'ru', 'ru']);
    foreach ($deliveries as $delivery) {
        expect($delivery)->toMatchArray([
            'account_id' => $id, 'purpose' => 'reset_password', 'lifetime' => '01:00:00', 'recipient' => $recipient,
            'kind' => 'identity.reset_password', 'stage' => 'pending', 'queued' => true,
        ]);
        $link = $keys->open('current', hex2bin($delivery['encrypted']), NotificationQueue::proofContext(
            $delivery['cause'], $delivery['recipient'], $delivery['kind'], new DateTimeImmutable($delivery['expires_at']),
        ));
        expect($link)->toStartWith('https://eventhub.example.test/'.$delivery['locale'].'/reset-password#proof=');
        parse_str(parse_url($link, PHP_URL_FRAGMENT), $fragment);
        expect(hash('sha256', $fragment['proof']))->toBe($delivery['digest'])
            ->and($delivery['subject'])->toContain('en' === $delivery['locale'] ? 'Reset' : 'Восстановление')
            ->and($delivery['body'])->not->toContain($fragment['proof']);
    }
});

it('requires browser protection and bounded input on both recovery endpoints', function (): void {
    $client = self::createClient();
    foreach (['password-recovery-requests', 'password-resets'] as $path) {
        expect(recoveryPost($client, $path, [], csrf: false)->getStatusCode())->toBe(403)
            ->and(recoveryPost($client, $path, [], origin: 'https://other.example.test')->getStatusCode())->toBe(403)
            ->and(recoveryPost($client, $path, str_repeat(' ', 65_537))->getStatusCode())->toBe(413)
            ->and(recoveryPost($client, $path, ['extra' => 'data'])->getStatusCode())->toBe(422);
    }
});

it('rejects unknown, expired, wrong-purpose and no-longer-eligible proofs without changing credentials', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $active = recoveryAccount($db, 'Eligible');
    $inactive = recoveryAccount($db, 'Inactive');
    $proofs = [
        rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
        recoveryProof($db, $active, ttl: -1),
        recoveryProof($db, $active, 'verify_email'),
        recoveryProof($db, $inactive),
        recoveryProof($db, recoveryAccount($db, 'Unverified', false)),
    ];
    $db->executeStatement('UPDATE identity_account SET active = FALSE WHERE id = ?', [$inactive]);
    foreach ($proofs as $proof) {
        $response = recoveryPost($client, 'password-resets', ['proof' => $proof, 'password' => 'replacement password']);
        expect($response->getStatusCode())->toBe(422)
            ->and($response->getContent())->not->toContain($proof, 'replacement password')
            ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
        $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        unset($problem['requestId']);
        $expected ??= $problem;
        expect($problem)->toMatchArray(['code' => 'INVALID_PROOF'])->toBe($expected);
    }
    expect($db->fetchOne("SELECT count(*) FROM identity_account WHERE email_key LIKE '%@password-recovery.example.test'
        AND (password_hash <> 'unchanged' OR credential_version <> 1)"))->toBe(0)
        ->and($db->fetchOne("SELECT count(*) FROM identity_proof p JOIN identity_account a ON a.id = p.account_id
            WHERE a.email_key LIKE '%@password-recovery.example.test' AND p.consumed_at IS NOT NULL"))->toBe(0);
});

it('revokes old credentials without changing verification or signing in the reset browser', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $oldPassword = 'original password';
    $newPassword = 'replacement password';
    $email = 'session@password-recovery.example.test';
    $id = recoveryAccount($db, 'Session', passwordHash: password_hash($oldPassword, PASSWORD_ARGON2ID));
    $verifiedAt = $db->fetchOne('SELECT email_verified_at FROM identity_account WHERE id = ?', [$id]);
    $proof = recoveryProof($db, $id);
    $sessionUrl = 'https://api.eventhub.example.test/api/identity/session';

    expect(recoveryPost($client, 'session', ['email' => $email, 'password' => $oldPassword])->getStatusCode())->toBe(200);
    $oldCookie = $client->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test');
    expect($oldCookie)->not->toBeNull();
    $client->getCookieJar()->clear();
    $client->request('GET', 'https://api.eventhub.example.test/api/identity/password-resets');
    expect($client->getResponse()->getStatusCode())->toBe(405);
    $response = recoveryPost($client, 'password-resets', ['proof' => $proof, 'password' => $newPassword]);
    expect($response->getStatusCode())->toBe(204)
        ->and($response->getContent())->toBe('')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
    $client->request('GET', $sessionUrl);
    expect($client->getResponse()->getStatusCode())->toBe(401);
    $client->getCookieJar()->set($oldCookie);
    $client->request('GET', $sessionUrl);
    expect($client->getResponse()->getStatusCode())->toBe(401)
        ->and(recoveryPost($client, 'session', ['email' => $email, 'password' => $oldPassword])->getStatusCode())->toBe(401)
        ->and(recoveryPost($client, 'session', ['email' => $email, 'password' => $newPassword])->getStatusCode())->toBe(200)
        ->and($db->fetchAssociative('SELECT email_verified_at, credential_version FROM identity_account WHERE id = ?', [$id]))
        ->toBe(['email_verified_at' => $verifiedAt, 'credential_version' => 2]);
});

it('serializes competing resets and checks proof expiry after the account lock', function (bool $expire): void {
    self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $id = recoveryAccount($db, 'Race');
    $proof = recoveryProof($db, $id);
    $workers = $inputs = $pids = [];
    $count = $expire ? 1 : 2;
    try {
        for ($index = 0; $index < $count; ++$index) {
            $input = $inputs[] = new InputStream();
            $worker = $workers[] = new Process([PHP_BINARY, 'tests/Support/verification-probe.php', 'password-resets'], dirname(__DIR__, 2), input: $input, timeout: 10);
            $worker->start();
            expect($worker->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, '"pid"')))->toBeTrue();
            $pids[] = json_decode(explode("\n", $worker->getOutput())[0], true, flags: JSON_THROW_ON_ERROR)['pid'];
        }
        $db->beginTransaction();
        $db->fetchOne('SELECT id FROM identity_account WHERE id = ? FOR UPDATE', [$id]);
        foreach ($inputs as $index => $input) {
            $input->write(json_encode(['proof' => $proof, 'password' => "replacement password $index"], JSON_THROW_ON_ERROR)."\n");
            $input->close();
        }
        $deadline = hrtime(true) + 1_500_000_000;
        do {
            foreach ($workers as $worker) {
                $worker->isRunning();
            }
            $waiting = $db->fetchOne("SELECT count(DISTINCT pid) FROM pg_locks
                WHERE pid IN (?, ?) AND locktype IN ('transactionid', 'tuple') AND NOT granted", [$pids[0], $pids[1] ?? $pids[0]]);
            if ($count !== $waiting) {
                usleep(5000);
            }
        } while ($count !== $waiting && hrtime(true) < $deadline);
        expect($waiting)->toBe($count);
        if ($expire) {
            $db->executeStatement("UPDATE identity_proof SET expires_at = statement_timestamp() - interval '1 second' WHERE account_id = ?", [$id]);
        }
        $db->commit();

        $results = [];
        foreach ($workers as $worker) {
            expect($worker->wait())->toBe(0);
            $results[] = json_decode(explode("\n", $worker->getOutput())[1], true, flags: JSON_THROW_ON_ERROR);
        }
        $current = $db->fetchAssociative('SELECT password_hash, credential_version FROM identity_account WHERE id = ?', [$id]);
        $consumed = $db->fetchOne('SELECT count(*) FROM identity_proof WHERE account_id = ? AND consumed_at IS NOT NULL', [$id]);
        if ($expire) {
            expect($results)->toBe([[422, 'INVALID_PROOF']])
                ->and($current)->toBe(['password_hash' => 'unchanged', 'credential_version' => 1])
                ->and($consumed)->toBe(0);
        } else {
            $winner = array_search([204, null], $results, true);
            expect($winner)->not->toBeFalse()
                ->and($results[1 - $winner])->toBe([422, 'INVALID_PROOF'])
                ->and($current['credential_version'])->toBe(2)
                ->and(password_verify("replacement password $winner", $current['password_hash']))->toBeTrue()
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
})->with(['same proof' => [false], 'expires while locked' => [true]]);
