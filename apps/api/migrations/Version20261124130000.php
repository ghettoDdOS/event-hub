<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record fenced payment attempts and their verified gateway result';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            ALTER TABLE public.payment_creation
                ADD COLUMN stage VARCHAR(16) NOT NULL DEFAULT 'planned',
                ADD COLUMN provider_id UUID UNIQUE,
                ADD COLUMN provider_status VARCHAR(16) CHECK (provider_status IN ('pending', 'succeeded', 'canceled')),
                ADD COLUMN redirect_url VARCHAR(2048),
                ADD CONSTRAINT payment_creation_result CHECK (
                    CASE stage
                        WHEN 'planned' THEN provider_id IS NULL AND provider_status IS NULL
                        WHEN 'started' THEN provider_status IS NULL
                        WHEN 'skipped' THEN provider_id IS NULL AND provider_status IS NULL
                        WHEN 'verified' THEN provider_id IS NOT NULL AND provider_status IS NOT NULL
                        ELSE false
                    END AND (redirect_url IS NULL OR (stage = 'verified' AND provider_status = 'pending'))
                )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.payment_creation IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Payment rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.payment_creation WHERE stage <> 'planned') THEN
                    RAISE EXCEPTION 'Payment attempts exist; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('ALTER TABLE public.payment_creation DROP CONSTRAINT payment_creation_result,
            DROP COLUMN redirect_url, DROP COLUMN provider_status, DROP COLUMN provider_id, DROP COLUMN stage');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
