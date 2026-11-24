<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261124080000;
use Psr\Log\NullLogger;

it('can recreate the empty audit storage but refuses to remove audit history', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $apply = static function (string $direction) use ($db): void {
        $migration = new Version20261124080000($db, new NullLogger());
        if ('up' === $direction) {
            $migration->up(new Schema());
        } else {
            $migration->down(new Schema());
        }
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    };
    $db->beginTransaction();
    try {
        $apply('down');
        expect($db->createSchemaManager()->tablesExist(['operations_audit']))->toBeFalse();
        $apply('up');
        expect($db->createSchemaManager()->tablesExist(['operations_audit']))->toBeTrue();
        $db->executeStatement("INSERT INTO operations_audit (target_id, action, subject, result, request_id)
            VALUES (gen_random_uuid(), 'identity.admin.bootstrap', 'admin', 'applied', 'fixture')");
        expect(fn () => $db->transactional(static fn () => $apply('down')))
            ->toThrow(DriverException::class, 'Operations audit history exists');
        expect($db->fetchOne('SELECT count(*) FROM operations_audit'))->toBe(1);
    } finally {
        $db->rollBack();
    }
});
