<?php

declare(strict_types=1);

use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;

it('serves liveness without a session or working dependencies', function (): void {
    $database = $_SERVER['TEST_DATABASE_URL'];
    $broker = $_SERVER['MESSENGER_TRANSPORT_DSN'];
    $_SERVER['TEST_DATABASE_URL'] = $_ENV['TEST_DATABASE_URL'] = 'postgresql://unused:private-db-secret@127.0.0.1:1/unused?serverVersion=17&connect_timeout=1';
    $_SERVER['MESSENGER_TRANSPORT_DSN'] = $_ENV['MESSENGER_TRANSPORT_DSN'] = 'amqp://unused:private-broker-secret@127.0.0.1:1/%2f/technical';
    try {
        $client = self::createClient();
        $client->request('GET', '/health/live');
        expect($client->getResponse()->getStatusCode())->toBe(204);
        expect($client->getResponse()->getContent())->toBe('');
        expect($client->getResponse()->headers->getCookies())->toBe([]);
        expect(self::getContainer()->get(Connection::class)->isConnected())->toBeFalse();
    } finally {
        $_SERVER['TEST_DATABASE_URL'] = $_ENV['TEST_DATABASE_URL'] = $database;
        $_SERVER['MESSENGER_TRANSPORT_DSN'] = $_ENV['MESSENGER_TRANSPORT_DSN'] = $broker;
    }
});

it('reports readiness for the migrated database and reachable broker', function (): void {
    $client = self::createClient();
    $client->request('GET', '/health/ready');
    expect($client->getResponse()->getStatusCode())->toBe(200);
    expect(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe(['status' => 'ready']);
    expect($client->getResponse()->headers->getCookies())->toBe([]);
});

it('reports a safe bounded readiness failure for an unavailable dependency', function (string $variable, string $unavailable): void {
    $previous = $_SERVER[$variable];
    $_SERVER[$variable] = $_ENV[$variable] = $unavailable;
    try {
        $client = self::createClient();
        $start = microtime(true);
        $client->request('GET', '/health/ready');
        expect($client->getResponse()->getStatusCode())->toBe(503);
        expect(microtime(true) - $start)->toBeLessThan(8);
        expect($client->getResponse()->headers->getCookies())->toBe([]);
        expect($client->getResponse()->getContent())->not->toContain('private-secret', '127.0.0.1', 'SQLSTATE', 'postgresql://', 'amqp://');
    } finally {
        $_SERVER[$variable] = $_ENV[$variable] = $previous;
    }
})->with([
    'database' => ['TEST_DATABASE_URL', 'postgresql://unused:private-secret@127.0.0.1:1/unused?serverVersion=17&connect_timeout=1'],
    'broker' => ['MESSENGER_TRANSPORT_DSN', 'amqp://unused:private-secret@127.0.0.1:1/%2f/technical'],
]);

it('bounds readiness when PostgreSQL accepts TCP but stalls its startup handshake', function (string $environment): void {
    $variable = 'test' === $environment ? 'TEST_DATABASE_URL' : 'DATABASE_URL';
    $previous = $_SERVER[$variable];
    $server = new Process([PHP_BINARY, 'tests/Support/stalled-postgres.php'], dirname(__DIR__, 2));
    $server->setTimeout(20);
    $kernel = new Kernel($environment, 'test' === $environment);
    $server->start();
    try {
        expect($server->waitUntil(static fn (string $type, string $output): bool => str_contains($output, '127.0.0.1:')))->toBeTrue();
        $address = trim($server->getOutput());
        $_SERVER[$variable] = $_ENV[$variable] = 'postgresql://unused:private-handshake-secret@'.$address.'/unused?serverVersion=17&charset=utf8&sslmode=disable&gssencmode=disable&connect_timeout=1';
        $start = microtime(true);
        $response = $kernel->handle(Request::create('/health/ready'));
        $elapsed = microtime(true) - $start;
        expect($server->getOutput())->toContain('startup received');
        expect($response->getStatusCode())->toBe(503);
        expect($elapsed)->toBeLessThan(6);
        expect($response->headers->getCookies())->toBe([]);
        expect($response->headers->get('Content-Type'))->toStartWith('application/problem+json');
        expect($response->getContent())->not->toContain('private-handshake-secret', $address, 'SQLSTATE', 'postgresql://');
    } finally {
        $kernel->shutdown();
        $server->stop();
        $_SERVER[$variable] = $_ENV[$variable] = $previous;
    }
})->with(['test', 'prod']);

it('does not report readiness while a migration is pending', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $version = 'DoctrineMigrations\\Version20261117143000';
    $db->executeStatement('DELETE FROM doctrine_migration_versions WHERE version = ?', [$version]);
    try {
        $client->request('GET', '/health/ready');
        expect($client->getResponse()->getStatusCode())->toBe(503);
    } finally {
        $db->executeStatement('INSERT INTO doctrine_migration_versions (version, executed_at, execution_time) VALUES (?, CURRENT_TIMESTAMP, 0)', [$version]);
    }
});
