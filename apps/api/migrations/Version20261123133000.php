<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123133000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist the rendered notification template snapshot independently of proof secrets';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('ALTER TABLE public.notification_delivery ADD COLUMN subject TEXT, ADD COLUMN body TEXT');
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.notification_delivery IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' OR EXISTS (SELECT FROM public.notification_delivery) THEN
                    RAISE EXCEPTION 'Notification rollback requires READ COMMITTED and no delivery history.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('ALTER TABLE public.notification_delivery DROP COLUMN body, DROP COLUMN subject');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
