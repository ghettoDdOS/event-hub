<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist original cancellation decisions and released places; refuse rollback once history exists';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE TABLE public.booking_cancellation (
                id UUID PRIMARY KEY,
                order_id UUID NOT NULL REFERENCES public.booking_order (id) ON DELETE RESTRICT,
                cancelled_at TIMESTAMPTZ NOT NULL,
                refund_decision VARCHAR(32) NOT NULL CHECK (refund_decision IN (
                    'notApplicable', 'notEligible', 'awaitingPaymentResolution', 'processing'
                ))
            )
            SQL);
        $this->addSql('CREATE INDEX booking_cancellation_order_idx ON public.booking_cancellation (order_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.booking_cancellation_registration (
                registration_id UUID PRIMARY KEY REFERENCES public.booking_registration (id) ON DELETE RESTRICT,
                cancellation_id UUID NOT NULL REFERENCES public.booking_cancellation (id) ON DELETE RESTRICT
            )
            SQL);
        $this->addSql('CREATE INDEX booking_cancellation_registration_idx ON public.booking_cancellation_registration (cancellation_id)');
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.booking_cancellation, public.booking_cancellation_registration IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Cancellation rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.booking_cancellation) THEN
                    RAISE EXCEPTION 'Cancellation history exists; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.booking_cancellation_registration, public.booking_cancellation');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
