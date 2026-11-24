<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124191000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index financial deliveries for a bounded operator history query';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE INDEX background_outbox_financial_history_idx
            ON public.background_outbox (message_type, reference_id, created_at DESC, id DESC)
            WHERE delivery_intent_id IS NULL AND message_type IN ('payment.create', 'payment.refund')
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('DROP INDEX public.background_outbox_financial_history_idx');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
