<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add Identity accounts, system roles and purpose-bound proof digests';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE TABLE public.identity_account (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                email_key TEXT COLLATE "C" NOT NULL UNIQUE CHECK (email_key <> ''),
                delivery_email TEXT NOT NULL CHECK (octet_length(delivery_email) BETWEEN 3 AND 254),
                display_name VARCHAR(128) NOT NULL CHECK (display_name <> ''),
                password_hash TEXT NOT NULL CHECK (password_hash <> ''),
                locale VARCHAR(2) NOT NULL CHECK (locale IN ('ru', 'en')),
                email_verified_at TIMESTAMPTZ,
                active BOOLEAN NOT NULL DEFAULT TRUE,
                employee BOOLEAN NOT NULL DEFAULT FALSE,
                credential_version INTEGER NOT NULL DEFAULT 1 CHECK (credential_version > 0),
                created_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp(),
                CHECK (email_verified_at IS NULL OR email_verified_at >= created_at)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.identity_account_role (
                account_id UUID NOT NULL REFERENCES public.identity_account (id) ON DELETE RESTRICT,
                role TEXT NOT NULL CHECK (role IN ('participant', 'organizer', 'admin')),
                PRIMARY KEY (account_id, role)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.identity_proof (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                account_id UUID NOT NULL REFERENCES public.identity_account (id) ON DELETE RESTRICT,
                purpose TEXT NOT NULL CHECK (purpose IN ('verify_email', 'reset_password')),
                digest BYTEA NOT NULL UNIQUE CHECK (octet_length(digest) = 32),
                created_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp(),
                expires_at TIMESTAMPTZ NOT NULL CHECK (expires_at > created_at),
                consumed_at TIMESTAMPTZ CHECK (consumed_at >= created_at AND consumed_at < expires_at)
            )
            SQL);
        $this->addSql('CREATE INDEX identity_proof_account_purpose_created_idx ON public.identity_proof (account_id, purpose, created_at DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.identity_account, public.identity_account_role, public.identity_proof IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Identity rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.identity_account) THEN
                    RAISE EXCEPTION 'Identity history exists; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.identity_proof, public.identity_account_role, public.identity_account');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
