<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist payment creation requests and gateway inbox; refuse rollback once financial history exists';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE TABLE public.payment_creation (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                order_id UUID NOT NULL UNIQUE REFERENCES public.booking_order (id) ON DELETE RESTRICT,
                provider_key VARCHAR(64) COLLATE "C" GENERATED ALWAYS AS ('eventhub-create-' || id::text) STORED UNIQUE,
                amount_minor BIGINT NOT NULL CHECK (amount_minor BETWEEN 1 AND 99999999999),
                currency VARCHAR(3) NOT NULL CHECK (currency = 'RUB'),
                request_bytes BYTEA NOT NULL CHECK (octet_length(request_bytes) BETWEEN 1 AND 65536),
                request_hash BYTEA NOT NULL CHECK (request_hash = sha256(request_bytes)),
                return_url VARCHAR(2048) NOT NULL,
                notification_url VARCHAR(2048) NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp()
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.payment_gateway_inbox (
                event_id UUID PRIMARY KEY,
                event_type VARCHAR(32) NOT NULL CHECK (event_type IN ('payment.succeeded', 'payment.canceled', 'refund.succeeded')),
                raw_body BYTEA NOT NULL CHECK (octet_length(raw_body) BETWEEN 1 AND 65536),
                body_hash BYTEA NOT NULL CHECK (body_hash = sha256(raw_body)),
                accepted_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp()
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.payment_creation, public.payment_gateway_inbox IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Payment rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.payment_creation) OR EXISTS (SELECT FROM public.payment_gateway_inbox) THEN
                    RAISE EXCEPTION 'Payment history exists; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.payment_gateway_inbox, public.payment_creation');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
