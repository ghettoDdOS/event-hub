<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117143000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'PostgreSQL sessions for Symfony 8.1 PdoSessionHandler (sess_lifetime stores expiry epoch)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
        $this->addSql('CREATE TABLE public.sessions (sess_id VARCHAR(128) NOT NULL PRIMARY KEY, sess_data BYTEA NOT NULL, sess_lifetime INTEGER NOT NULL, sess_time INTEGER NOT NULL)');
        // New empty table, in the same transaction: no live rows to block.
        $this->addSql('CREATE INDEX sess_lifetime_idx ON public.sessions (sess_lifetime)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
        $this->addSql('DROP TABLE public.sessions');
    }
}
