<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep safe participant CSV failure categories for status consumers';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            ALTER TABLE public.participant_csv_export ADD COLUMN failure_code VARCHAR(32) COLLATE "C"
                CHECK (failure_code IS NULL OR failure_code IN ('EXPORT_TOO_LARGE', 'EXPORT_ACCESS_REVOKED', 'EXPORT_PROCESSING_FAILED'))
            SQL);
        $this->addSql('CREATE UNIQUE INDEX participant_csv_artifact_idx ON public.participant_csv_export (artifact_key) WHERE artifact_key IS NOT NULL');
        $this->addSql('CREATE INDEX participant_csv_expiry_idx ON public.participant_csv_export (expires_at, id) WHERE artifact_key IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.participant_csv_export IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM public.participant_csv_export WHERE failure_code IS NOT NULL) THEN
                    RAISE EXCEPTION 'CSV failure history exists; keep the additive schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP INDEX public.participant_csv_expiry_idx');
        $this->addSql('DROP INDEX public.participant_csv_artifact_idx');
        $this->addSql('ALTER TABLE public.participant_csv_export DROP COLUMN failure_code');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
