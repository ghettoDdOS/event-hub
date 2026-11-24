<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add operations audit without modifying existing Identity tables';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE TABLE public.operations_audit (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                actor_account_id UUID,
                target_id UUID NOT NULL,
                action VARCHAR(64) NOT NULL CHECK (action <> ''),
                subject VARCHAR(64) NOT NULL CHECK (subject <> ''),
                result VARCHAR(32) NOT NULL CHECK (result <> ''),
                request_id VARCHAR(128) NOT NULL CHECK (request_id ~ '^[A-Za-z0-9._-]{1,128}$'),
                created_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp()
            )
            SQL);
        $this->addSql('CREATE INDEX operations_audit_target_idx ON public.operations_audit (target_id, id)');
        $this->addSql("CREATE UNIQUE INDEX operations_audit_admin_bootstrap_once_idx ON public.operations_audit (action) WHERE action = 'identity.admin.bootstrap'");
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.operations_audit IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Operations audit rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.operations_audit) THEN
                    RAISE EXCEPTION 'Operations audit history exists; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.operations_audit');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
