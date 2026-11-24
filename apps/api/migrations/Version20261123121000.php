<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123121000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Transactional reschedule intents; no mail delivery; rollback refuses pending history';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
        $this->addSql('CREATE TABLE content_outbox (
            generation BIGINT NOT NULL, event_id UUID NOT NULL,
            previous_start TIMESTAMPTZ NOT NULL, new_start TIMESTAMPTZ NOT NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (generation,event_id), CHECK (previous_start <> new_start)
        )');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->isTransactionActive()
            || true !== $this->connection->fetchOne('SELECT pg_try_advisory_xact_lock(1162363720, 1)'), 'Stop synchronization before rollback.');
        $this->abortIf(!in_array($this->connection->fetchOne('SELECT count(*) FROM content_outbox'), [0, '0'], true), 'Reschedule intents must be preserved.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
        $this->addSql('DROP TABLE content_outbox');
    }
}
