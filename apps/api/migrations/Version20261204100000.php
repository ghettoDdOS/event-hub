<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Associate participant CSV exports with immutable private artifacts';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            ALTER TABLE public.participant_csv_export ADD COLUMN artifact_key VARCHAR(80) COLLATE "C"
                CHECK (artifact_key IS NULL OR artifact_key ~ '^[0-9a-f]{32}\.csv$')
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.participant_csv_export IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM public.participant_csv_export WHERE artifact_key IS NOT NULL) THEN
                    RAISE EXCEPTION 'Private CSV artifacts exist; retain the additive schema and cleanup.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('ALTER TABLE public.participant_csv_export DROP COLUMN artifact_key');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
