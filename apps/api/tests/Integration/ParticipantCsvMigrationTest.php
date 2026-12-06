<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261203100000;
use DoctrineMigrations\Version20261204100000;
use DoctrineMigrations\Version20261204110000;
use Psr\Log\NullLogger;

it('recreates empty CSV storage but refuses to discard requests, artifacts or failure history', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $versions = [Version20261203100000::class, Version20261204100000::class, Version20261204110000::class];
    /** @param class-string<AbstractMigration> $version */
    $apply = static function (string $version, bool $up) use ($db): void {
        $migration = new $version($db, new NullLogger());
        $up ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    };
    $db->beginTransaction();
    try {
        foreach (array_reverse($versions) as $version) {
            $apply($version, false);
        }
        expect($db->createSchemaManager()->tablesExist(['participant_csv_export']))->toBeFalse();
        foreach ($versions as $version) {
            $apply($version, true);
        }
        $actor = $db->fetchOne(<<<'SQL'
            INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale)
            VALUES ('csv-migration@example.test', 'csv-migration@example.test', 'CSV fixture', 'fixture', 'en') RETURNING id
            SQL);
        $id = $db->fetchOne(<<<'SQL'
            INSERT INTO participant_csv_export (id, actor_id, event_id, request_digest)
            VALUES (gen_random_uuid(), ?, gen_random_uuid(), decode(?, 'hex')) RETURNING id
            SQL, [$actor, str_repeat('00', 32)]);
        expect(fn () => $db->transactional(static fn () => $apply(Version20261203100000::class, false)))
            ->toThrow(DriverException::class, 'Participant CSV export history exists');
        $db->executeStatement('UPDATE participant_csv_export SET artifact_key = ? WHERE id = ?', [str_repeat('a', 32).'.csv', $id]);
        expect(fn () => $db->transactional(static fn () => $apply(Version20261204100000::class, false)))
            ->toThrow(DriverException::class, 'Private CSV artifacts exist');
        $db->executeStatement("UPDATE participant_csv_export SET status = 'failed', failure_code = 'EXPORT_TOO_LARGE' WHERE id = ?", [$id]);
        expect(fn () => $db->transactional(static fn () => $apply(Version20261204110000::class, false)))
            ->toThrow(DriverException::class, 'CSV failure history exists');
        expect($db->fetchAssociative('SELECT artifact_key, failure_code FROM participant_csv_export WHERE id = ?', [$id]))
            ->toBe(['artifact_key' => str_repeat('a', 32).'.csv', 'failure_code' => 'EXPORT_TOO_LARGE']);
    } finally {
        $db->rollBack();
    }
});
