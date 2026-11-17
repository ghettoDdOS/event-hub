<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;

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
