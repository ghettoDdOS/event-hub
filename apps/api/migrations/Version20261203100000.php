<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store participant CSV export requests before background processing';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE TABLE public.participant_csv_export (
                id UUID PRIMARY KEY,
                actor_id UUID NOT NULL REFERENCES public.identity_account (id) ON DELETE RESTRICT,
                event_id UUID NOT NULL,
                filter_status VARCHAR(16) COLLATE "C"
                    CHECK (filter_status IS NULL OR filter_status IN ('held', 'confirmed', 'expired', 'cancelled')),
                request_digest BYTEA NOT NULL CHECK (octet_length(request_digest) = 32),
                status VARCHAR(16) NOT NULL DEFAULT 'preparing'
                    CHECK (status IN ('preparing', 'ready', 'failed', 'expired')),
                created_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp(),
                ready_at TIMESTAMPTZ,
                expires_at TIMESTAMPTZ,
                CHECK (ready_at IS NULL OR ready_at >= created_at),
                CHECK (expires_at IS NULL OR ready_at IS NOT NULL AND expires_at >= ready_at)
            )
            SQL);
        $this->addSql('CREATE INDEX participant_csv_export_actor_idx ON public.participant_csv_export (actor_id, created_at DESC, id DESC)');
        $this->addSql('CREATE INDEX participant_csv_export_event_idx ON public.participant_csv_export (event_id, created_at DESC, id DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.participant_csv_export IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM public.participant_csv_export) THEN
                    RAISE EXCEPTION 'Participant CSV export history exists; keep the additive schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.participant_csv_export');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
