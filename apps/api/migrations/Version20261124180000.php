<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track resumable reschedule fanout and canonical recipient deduplication';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('ALTER TABLE public.booking_reschedule_receipt
            ADD COLUMN fanout_after_id BIGINT NOT NULL DEFAULT 0, ADD COLUMN fanout_completed_at TIMESTAMPTZ');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.booking_reschedule_recipient (
                receipt_id UUID NOT NULL REFERENCES public.booking_reschedule_receipt (id) ON DELETE RESTRICT,
                recipient_digest BYTEA NOT NULL CHECK (octet_length(recipient_digest) = 32),
                PRIMARY KEY (receipt_id, recipient_digest)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.booking_reschedule_receipt, public.booking_reschedule_recipient IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Reschedule fanout rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.booking_reschedule_recipient)
                    OR EXISTS (SELECT FROM public.booking_reschedule_receipt WHERE fanout_after_id <> 0 OR fanout_completed_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'Reschedule fanout history exists; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.booking_reschedule_recipient');
        $this->addSql('ALTER TABLE public.booking_reschedule_receipt DROP COLUMN fanout_after_id, DROP COLUMN fanout_completed_at');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
