<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123123000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow retry outbox rows to preserve the initial delivery identity; rollback requires no retry history';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('ALTER TABLE public.background_outbox ADD COLUMN delivery_intent_id UUID');
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.background_outbox IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Background retry rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.background_outbox WHERE delivery_intent_id IS NOT NULL) THEN
                    RAISE EXCEPTION 'Background retry history exists; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('ALTER TABLE public.background_outbox DROP COLUMN delivery_intent_id');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
