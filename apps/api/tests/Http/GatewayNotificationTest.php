<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

const GATEWAY_TEST_KEY = 'fixture-local-notification-key';
const GATEWAY_TEST_EVENT = '386e6b42-3997-46bc-8a19-540486a67e6c';

function gatewayTestBody(): string
{
    return json_encode([
        'id' => GATEWAY_TEST_EVENT,
        'type' => 'notification',
        'event' => 'payment.succeeded',
        'created_at' => '2026-11-24T09:00:00.000Z',
        'object' => [
            'id' => 'c7d09f31-9c3b-455e-a6a3-7f67ee7e5f75',
            'status' => 'succeeded',
            'paid' => true,
            'amount' => ['value' => '597.00', 'currency' => 'RUB'],
            'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
            'description' => null,
            'metadata' => (object) [],
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'https://gateway.example.test/pay/c7d09f31-9c3b-455e-a6a3-7f67ee7e5f75'],
            'created_at' => '2026-11-24T08:50:00.000Z',
            'expires_at' => '2026-11-24T09:05:00.000Z',
            'captured_at' => '2026-11-24T09:00:00.000Z',
            'test' => true,
        ],
    ], JSON_THROW_ON_ERROR);
}

function gatewayTestRequest(KernelBrowser $client, string $body, array $headers = [], string $path = '/webhooks/gateway', string $method = 'POST'): Response
{
    $client->request($method, $path, server: $headers + [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GATEWAY_EVENT_ID' => GATEWAY_TEST_EVENT,
        'HTTP_X_GATEWAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, GATEWAY_TEST_KEY),
    ], content: $body);

    return $client->getResponse();
}

beforeEach(function (): void {
    $this->previousGatewayKey = $_SERVER['PAYMENT_WEBHOOK_SECRET'] ?? null;
    $_SERVER['PAYMENT_WEBHOOK_SECRET'] = $_ENV['PAYMENT_WEBHOOK_SECRET'] = GATEWAY_TEST_KEY;
});

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement("DELETE FROM background_outbox WHERE message_type = 'payment.gateway_event' AND reference_id = ?", [GATEWAY_TEST_EVENT]);
    $db->executeStatement('DELETE FROM payment_gateway_inbox WHERE event_id = ?', [GATEWAY_TEST_EVENT]);
    if (null === $this->previousGatewayKey) {
        unset($_ENV['PAYMENT_WEBHOOK_SECRET'], $_SERVER['PAYMENT_WEBHOOK_SECRET']);
    } else {
        $_SERVER['PAYMENT_WEBHOOK_SECRET'] = $_ENV['PAYMENT_WEBHOOK_SECRET'] = $this->previousGatewayKey;
    }
});

it('acknowledges the exact signed bytes only after durable inbox and outbox commit', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $body = " \n".gatewayTestBody()."\n";

    foreach ([1, 2] as $_) {
        $response = gatewayTestRequest($client, $body);
        expect($response->getStatusCode())->toBe(204)
            ->and($response->getContent())->toBe('')
            ->and($response->headers->getCookies())->toBe([])
            ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    }
    $response = gatewayTestRequest($client, trim($body));
    expect($response->getStatusCode())->toBe(409)
        ->and($response->getContent())->not->toContain($body, '597.00');
    expect($db->fetchAssociative(<<<'SQL'
        SELECT i.event_type, convert_from(i.raw_body, 'UTF8') AS body, encode(i.body_hash, 'hex') AS digest, o.schema_version
        FROM payment_gateway_inbox i JOIN background_outbox o ON o.reference_id = i.event_id
        WHERE i.event_id = ? AND o.message_type = 'payment.gateway_event'
        SQL, [GATEWAY_TEST_EVENT]))->toBe(['event_type' => 'payment.succeeded', 'body' => $body, 'digest' => hash('sha256', $body), 'schema_version' => 1])
        ->and($db->fetchOne('SELECT COUNT(*) FROM background_outbox WHERE reference_id = ?', [GATEWAY_TEST_EVENT]))->toBe(1);
});

it('rejects unsigned, altered and malformed deliveries without weakening browser CSRF', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $body = gatewayTestBody();
    $signature = 'sha256='.hash_hmac('sha256', $body, GATEWAY_TEST_KEY);
    foreach ([
        [$body, ['HTTP_X_GATEWAY_SIGNATURE' => ''], 403],
        [$body, ['HTTP_X_GATEWAY_SIGNATURE' => "$signature,$signature"], 403],
        ["\n".$body, ['HTTP_X_GATEWAY_SIGNATURE' => $signature], 403],
        [$body, ['HTTP_X_GATEWAY_EVENT_ID' => 'f84ffeab-9755-4a90-832b-44b013ca7fc6'], 400],
        [$body, ['CONTENT_TYPE' => 'text/plain'], 415],
        ['{', [], 400],
        [str_repeat('x', 65537), [], 413],
        [str_replace('"RUB"', '"USD"', $body), [], 422],
        [str_replace('payment.succeeded', 'payment.pending', $body), [], 422],
        [str_replace('"paid":true', '"paid":false', $body), [], 422],
    ] as [$raw, $headers, $status]) {
        $response = gatewayTestRequest($client, $raw, $headers);
        expect($response->getStatusCode())->toBe($status)
            ->and($response->headers->get('Content-Type'))->toBe('application/problem+json')
            ->and($response->getContent())->not->toContain(GATEWAY_TEST_KEY, $signature, '597.00');
    }
    expect(gatewayTestRequest($client, $body, path: '/api/orders')->getStatusCode())->toBe(403)
        ->and(gatewayTestRequest($client, $body, path: '/webhooks/gateway-other')->getStatusCode())->toBe(404)
        ->and(gatewayTestRequest($client, $body, method: 'PUT')->getStatusCode())->toBe(405)
        ->and($db->fetchOne('SELECT COUNT(*) FROM payment_gateway_inbox WHERE event_id = ?', [GATEWAY_TEST_EVENT]))->toBe(0);
});

it('does not acknowledge a storage outage or an outbox rollback', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement("ALTER TABLE background_outbox ADD CONSTRAINT gateway_inbox_test_reject CHECK (message_type <> 'payment.gateway_event')");
    try {
        $blocked = gatewayTestRequest($client, gatewayTestBody());
        expect($blocked->getStatusCode())->toBe(503)
            ->and($blocked->getContent())->not->toContain('gateway_inbox_test_reject', 'SQLSTATE')
            ->and($db->fetchOne('SELECT COUNT(*) FROM payment_gateway_inbox WHERE event_id = ?', [GATEWAY_TEST_EVENT]))->toBe(0);
    } finally {
        $db->executeStatement('ALTER TABLE background_outbox DROP CONSTRAINT gateway_inbox_test_reject');
    }
    $previous = $_SERVER['TEST_DATABASE_URL'];
    $_SERVER['TEST_DATABASE_URL'] = $_ENV['TEST_DATABASE_URL'] = 'postgresql://unused:fixture-unavailable@127.0.0.1:1/unused?serverVersion=17&connect_timeout=1';
    try {
        $offline = gatewayTestRequest($client, gatewayTestBody());
        expect($offline->getStatusCode())->toBe(503)
            ->and($offline->getContent())->not->toContain('fixture-unavailable', 'postgresql://');
    } finally {
        $_SERVER['TEST_DATABASE_URL'] = $_ENV['TEST_DATABASE_URL'] = $previous;
    }
    expect(gatewayTestRequest($client, gatewayTestBody())->getStatusCode())->toBe(204);
});
