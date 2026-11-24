<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record fenced refund attempts and verified provider refund IDs';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            ALTER TABLE public.payment_refund
                ADD COLUMN stage VARCHAR(12) NOT NULL DEFAULT 'planned',
                ADD COLUMN provider_refund_id UUID UNIQUE,
                ADD COLUMN succeeded_at TIMESTAMPTZ,
                ADD CONSTRAINT payment_refund_state CHECK (
                    CASE stage
                        WHEN 'planned' THEN provider_refund_id IS NULL AND succeeded_at IS NULL
                        WHEN 'started' THEN succeeded_at IS NULL
                        WHEN 'succeeded' THEN provider_refund_id IS NOT NULL AND succeeded_at IS NOT NULL
                        ELSE false
                    END
                )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.payment_refund IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Refund rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.payment_refund WHERE stage <> 'planned') THEN
                    RAISE EXCEPTION 'Refund attempts exist; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('ALTER TABLE public.payment_refund DROP CONSTRAINT payment_refund_state,
            DROP COLUMN succeeded_at, DROP COLUMN provider_refund_id, DROP COLUMN stage');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
