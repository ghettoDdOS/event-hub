<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store one durable scheduler receipt per booking expiry';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE TABLE public.booking_expiry_schedule (
                order_id UUID PRIMARY KEY REFERENCES public.booking_order (id) ON DELETE RESTRICT,
                scheduled_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp()
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.booking_expiry_schedule IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Booking expiry rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.booking_expiry_schedule) THEN
                    RAISE EXCEPTION 'Booking expiry schedules exist; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.booking_expiry_schedule');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
