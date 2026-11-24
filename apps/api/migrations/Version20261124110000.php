<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retain acknowledged Content reschedule transitions independently of the Content journal';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE TABLE public.booking_reschedule_receipt (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                source VARCHAR(64) COLLATE "C" NOT NULL CHECK (source <> ''),
                generation BIGINT NOT NULL CHECK (generation > 0),
                event_id UUID NOT NULL,
                previous_start TIMESTAMPTZ NOT NULL,
                new_start TIMESTAMPTZ NOT NULL CHECK (previous_start <> new_start),
                imported_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp(),
                UNIQUE (source, generation, event_id)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.booking_reschedule_receipt IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Reschedule rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.booking_reschedule_receipt) THEN
                    RAISE EXCEPTION 'Reschedule receipts exist; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.booking_reschedule_receipt');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
