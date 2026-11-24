<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add durable background storage; schema rollback is only permitted before any work is persisted';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE TABLE public.background_outbox (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                intent_key VARCHAR(255) NOT NULL UNIQUE,
                message_type VARCHAR(128) NOT NULL,
                schema_version INTEGER NOT NULL CHECK (schema_version > 0),
                reference_id UUID NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                available_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                published_at TIMESTAMPTZ,
                attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                error_code VARCHAR(64),
                lease_owner VARCHAR(128),
                lease_expires_at TIMESTAMPTZ,
                fencing_token BIGINT NOT NULL DEFAULT 0 CHECK (fencing_token >= 0),
                CHECK ((lease_owner IS NULL AND lease_expires_at IS NULL)
                    OR (lease_owner IS NOT NULL AND lease_expires_at IS NOT NULL AND fencing_token > 0))
            )
            SQL);
        $this->addSql('CREATE INDEX background_outbox_pending_idx ON public.background_outbox (available_at, id) WHERE published_at IS NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.background_delivery (
                consumer VARCHAR(128) NOT NULL,
                intent_id UUID NOT NULL,
                stage VARCHAR(32) NOT NULL DEFAULT 'pending',
                attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                next_attempt_at TIMESTAMPTZ,
                error_code VARCHAR(64),
                result_reference_id UUID,
                updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                lease_owner VARCHAR(128),
                lease_expires_at TIMESTAMPTZ,
                fencing_token BIGINT NOT NULL DEFAULT 0 CHECK (fencing_token >= 0),
                PRIMARY KEY (consumer, intent_id),
                CHECK ((lease_owner IS NULL AND lease_expires_at IS NULL)
                    OR (lease_owner IS NOT NULL AND lease_expires_at IS NOT NULL AND fencing_token > 0))
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.notification_delivery (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                cause VARCHAR(255) NOT NULL,
                recipient VARCHAR(254) NOT NULL,
                kind VARCHAR(128) NOT NULL,
                locale VARCHAR(2) NOT NULL CHECK (locale IN ('ru', 'en')),
                template_version INTEGER NOT NULL CHECK (template_version > 0),
                stage VARCHAR(32) NOT NULL DEFAULT 'pending',
                attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                next_attempt_at TIMESTAMPTZ,
                error_code VARCHAR(64),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                lease_owner VARCHAR(128),
                lease_expires_at TIMESTAMPTZ,
                fencing_token BIGINT NOT NULL DEFAULT 0 CHECK (fencing_token >= 0),
                proof_ciphertext BYTEA,
                proof_key_id VARCHAR(128),
                proof_expires_at TIMESTAMPTZ,
                UNIQUE (cause, recipient, kind),
                CHECK ((lease_owner IS NULL AND lease_expires_at IS NULL)
                    OR (lease_owner IS NOT NULL AND lease_expires_at IS NOT NULL AND fencing_token > 0)),
                CHECK ((proof_ciphertext IS NULL AND proof_key_id IS NULL AND proof_expires_at IS NULL)
                    OR (proof_ciphertext IS NOT NULL AND proof_key_id IS NOT NULL AND proof_expires_at IS NOT NULL))
            )
            SQL);
        $this->addSql('CREATE INDEX notification_delivery_proof_expiry_idx ON public.notification_delivery (proof_expires_at) WHERE proof_expires_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        // Check after acquiring the same locks DROP would take, so a writer cannot race the check.
        $this->addSql('LOCK TABLE public.background_outbox, public.background_delivery, public.notification_delivery IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Durable background rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.background_outbox)
                    OR EXISTS (SELECT FROM public.background_delivery)
                    OR EXISTS (SELECT FROM public.notification_delivery) THEN
                    RAISE EXCEPTION 'Durable background history exists; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.notification_delivery, public.background_delivery, public.background_outbox');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
