<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reserve refund allocations and immutable gateway requests before I/O; refuse rollback with financial history';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE TABLE public.payment_refund (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                payment_id UUID NOT NULL REFERENCES public.payment_creation (id) ON DELETE RESTRICT,
                provider_payment_id UUID NOT NULL REFERENCES public.payment_creation (provider_id) ON DELETE RESTRICT,
                provider_key VARCHAR(64) COLLATE "C" GENERATED ALWAYS AS ('eventhub-refund-' || id::text) STORED UNIQUE,
                reason VARCHAR(16) NOT NULL CHECK (reason IN ('compensation', 'cancellation')),
                cause_id UUID NOT NULL,
                amount_minor BIGINT NOT NULL CHECK (amount_minor BETWEEN 1 AND 99999999999),
                request_bytes BYTEA NOT NULL CHECK (octet_length(request_bytes) BETWEEN 1 AND 65536),
                request_hash BYTEA NOT NULL CHECK (request_hash = sha256(request_bytes)),
                created_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp(),
                UNIQUE (payment_id, reason, cause_id)
            )
            SQL);
        $this->addSql('CREATE INDEX payment_refund_provider_payment_idx ON public.payment_refund (provider_payment_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.payment_refund_allocation (
                registration_id UUID PRIMARY KEY REFERENCES public.booking_registration (id) ON DELETE RESTRICT,
                refund_id UUID NOT NULL REFERENCES public.payment_refund (id) ON DELETE RESTRICT,
                amount_minor BIGINT NOT NULL CHECK (amount_minor BETWEEN 1 AND 99999999999)
            )
            SQL);
        $this->addSql('CREATE INDEX payment_refund_allocation_refund_idx ON public.payment_refund_allocation (refund_id)');
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.payment_refund, public.payment_refund_allocation IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Refund rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.payment_refund) THEN
                    RAISE EXCEPTION 'Refund history exists; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.payment_refund_allocation, public.payment_refund');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
