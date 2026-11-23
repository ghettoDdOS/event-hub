<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123120500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Durable CMS read model and synchronization state; rollback only before first accepted snapshot';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
        $this->addSql("CREATE TABLE content_sync_state (
            id SMALLINT PRIMARY KEY CHECK (id = 1),
            generation BIGINT NOT NULL DEFAULT 0 CHECK (generation >= 0),
            checksum VARCHAR(64), snapshot_id UUID, source_created_at TIMESTAMPTZ,
            last_attempt_at TIMESTAMPTZ, last_success_at TIMESTAMPTZ,
            result VARCHAR(32) NOT NULL DEFAULT 'never',
            duration_ms INTEGER
        )");
        $this->addSql('INSERT INTO content_sync_state (id) VALUES (1)');
        $this->addSql("CREATE TABLE content_document (
            id UUID PRIMARY KEY, kind VARCHAR(8) NOT NULL CHECK (kind IN ('city','topic','venue','speaker','event')),
            generation BIGINT NOT NULL CHECK (generation > 0), document JSONB NOT NULL
        )");
        // Both tables are new and empty, so these indexes cannot block existing business writes.
        $this->addSql('CREATE INDEX content_document_kind_id ON content_document (kind, id)');
    }

    public function down(Schema $schema): void
    {
        // Share the sync fence until the migration transaction commits its DROP.
        $this->abortIf(!$this->connection->isTransactionActive()
            || true !== $this->connection->fetchOne('SELECT pg_try_advisory_xact_lock(1162363720, 1)'), 'Stop synchronization before rollback.');
        $this->abortIf(!in_array($this->connection->fetchOne('SELECT generation FROM content_sync_state WHERE id = 1'), [0, '0'], true)
            || !in_array($this->connection->fetchOne('SELECT count(*) FROM content_document'), [0, '0'], true), 'Accepted content must be preserved; stop synchronization and keep the additive schema.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
        $this->addSql('DROP TABLE content_document');
        $this->addSql('DROP TABLE content_sync_state');
    }
}
