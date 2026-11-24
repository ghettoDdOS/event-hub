<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261124120000;
use DoctrineMigrations\Version20261124150000;
use Psr\Log\NullLogger;

function runPaymentMigration(Connection $db, bool $up, string $version = Version20261124120000::class): void
{
    $migration = new $version($db, new NullLogger());
    if (!$migration instanceof AbstractMigration) {
        throw new LogicException('Expected a migration.');
    }
    $up ? $migration->up(new Schema()) : $migration->down(new Schema());
    foreach ($migration->getSql() as $query) {
        $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
    }
}

it('rolls down and up only before the gateway history exists in the test database', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $tables = ['payment_creation', 'payment_gateway_inbox'];
    expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
    $db->beginTransaction();
    try {
        runPaymentMigration($db, false, Version20261124150000::class);
        runPaymentMigration($db, false);
        expect($db->createSchemaManager()->tablesExist($tables))->toBeFalse();
        runPaymentMigration($db, true);
        expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();

        $body = '{"event":"payment.succeeded"}';
        expect($db->executeStatement(<<<'SQL'
            INSERT INTO payment_gateway_inbox (event_id, event_type, raw_body, body_hash)
            VALUES (gen_random_uuid(), 'payment.succeeded', convert_to(?, 'UTF8'), decode(?, 'hex'))
            SQL, [$body, hash('sha256', $body)]))->toBe(1);
        expect(fn () => $db->transactional(static fn (Connection $db) => runPaymentMigration($db, false)))
            ->toThrow(DriverException::class, 'Payment history exists')
            ->and($db->fetchOne('SELECT COUNT(*) FROM payment_gateway_inbox'))->toBe(1);
    } finally {
        $db->rollBack();
    }
});

it('rolls the refund ledger down and up on the empty test schema', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $tables = ['payment_refund', 'payment_refund_allocation'];
    expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
    $db->beginTransaction();
    try {
        runPaymentMigration($db, false, Version20261124150000::class);
        expect($db->createSchemaManager()->tablesExist($tables))->toBeFalse();
        runPaymentMigration($db, true, Version20261124150000::class);
        expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
    } finally {
        $db->rollBack();
    }
});
