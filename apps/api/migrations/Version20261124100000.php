<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add Booking orders, active registrations, generation periods and durable command receipts; rollback only before history exists';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE TABLE public.booking_order (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                event_id UUID NOT NULL,
                owner_id UUID NOT NULL REFERENCES public.identity_account (id) ON DELETE RESTRICT,
                status VARCHAR(12) NOT NULL CHECK (status IN ('held', 'confirmed', 'expired', 'cancelled')),
                currency VARCHAR(3) NOT NULL CHECK (currency = 'RUB'),
                unit_price_minor BIGINT NOT NULL CHECK (unit_price_minor BETWEEN 0 AND 99999999999),
                total_minor BIGINT NOT NULL CHECK (total_minor BETWEEN 0 AND 99999999999),
                participant_count SMALLINT NOT NULL CHECK (participant_count BETWEEN 1 AND 3),
                content_generation BIGINT NOT NULL CHECK (content_generation > 0),
                event_starts_at TIMESTAMPTZ NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                hold_expires_at TIMESTAMPTZ,
                confirmed_at TIMESTAMPTZ CHECK (confirmed_at >= created_at),
                expired_at TIMESTAMPTZ CHECK (expired_at >= hold_expires_at),
                cancelled_at TIMESTAMPTZ CHECK (cancelled_at >= created_at),
                UNIQUE (id, event_id, unit_price_minor),
                CHECK (total_minor = unit_price_minor * participant_count),
                CHECK ((unit_price_minor = 0) = (hold_expires_at IS NULL)),
                CHECK (hold_expires_at = created_at + INTERVAL '900 seconds'),
                CHECK (status <> 'held' OR (hold_expires_at IS NOT NULL AND confirmed_at IS NULL)),
                CHECK (status <> 'confirmed' OR confirmed_at IS NOT NULL),
                CHECK (status <> 'expired' OR (hold_expires_at IS NOT NULL AND expired_at IS NOT NULL)),
                CHECK (status <> 'cancelled' OR cancelled_at IS NOT NULL)
            )
            SQL);
        $this->addSql('CREATE INDEX booking_order_owner_created_idx ON public.booking_order (owner_id, created_at DESC, id DESC)');
        $this->addSql("CREATE INDEX booking_order_held_expiry_idx ON public.booking_order (hold_expires_at, id) WHERE status = 'held'");
        $this->addSql('CREATE INDEX booking_order_event_idx ON public.booking_order (event_id, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.booking_registration (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                order_id UUID NOT NULL,
                event_id UUID NOT NULL,
                email_key TEXT COLLATE "C" NOT NULL CHECK (email_key <> ''),
                delivery_email TEXT NOT NULL CHECK (octet_length(delivery_email) BETWEEN 3 AND 254),
                display_name VARCHAR(128) NOT NULL CHECK (display_name <> ''),
                locale VARCHAR(2) NOT NULL CHECK (locale IN ('ru', 'en')),
                status VARCHAR(12) NOT NULL CHECK (status IN ('held', 'confirmed', 'expired', 'cancelled')),
                unit_price_minor BIGINT NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                confirmed_at TIMESTAMPTZ CHECK (confirmed_at >= created_at),
                expired_at TIMESTAMPTZ CHECK (expired_at >= created_at),
                cancelled_at TIMESTAMPTZ CHECK (cancelled_at >= created_at),
                UNIQUE (id, event_id),
                FOREIGN KEY (order_id, event_id, unit_price_minor)
                    REFERENCES public.booking_order (id, event_id, unit_price_minor) ON DELETE RESTRICT,
                CHECK (status <> 'held' OR (unit_price_minor > 0 AND confirmed_at IS NULL)),
                CHECK (status <> 'confirmed' OR confirmed_at IS NOT NULL),
                CHECK (status <> 'expired' OR (unit_price_minor > 0 AND expired_at IS NOT NULL)),
                CHECK (status <> 'cancelled' OR cancelled_at IS NOT NULL)
            )
            SQL);
        $this->addSql("CREATE UNIQUE INDEX booking_registration_active_email_idx
            ON public.booking_registration (event_id, email_key) WHERE status IN ('held', 'confirmed')");
        $this->addSql('CREATE INDEX booking_registration_event_status_idx ON public.booking_registration (event_id, status)');
        $this->addSql('CREATE INDEX booking_registration_order_idx ON public.booking_registration (order_id, id)');
        $this->addSql('CREATE INDEX booking_registration_email_created_idx ON public.booking_registration (email_key, created_at DESC, id DESC)');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.booking_registration_period (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                registration_id UUID NOT NULL,
                event_id UUID NOT NULL,
                source VARCHAR(64) COLLATE "C" NOT NULL CHECK (source <> ''),
                start_generation BIGINT NOT NULL CHECK (start_generation > 0),
                end_generation BIGINT CHECK (end_generation >= start_generation),
                started_at TIMESTAMPTZ NOT NULL,
                ended_at TIMESTAMPTZ CHECK (ended_at >= started_at),
                FOREIGN KEY (registration_id, event_id) REFERENCES public.booking_registration (id, event_id) ON DELETE RESTRICT,
                CHECK ((end_generation IS NULL) = (ended_at IS NULL))
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX booking_period_open_idx ON public.booking_registration_period (registration_id) WHERE end_generation IS NULL');
        $this->addSql('CREATE INDEX booking_period_registration_idx ON public.booking_registration_period (registration_id, id)');
        $this->addSql('CREATE INDEX booking_period_event_source_idx ON public.booking_registration_period (event_id, source, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE public.command_receipt (
                actor_id UUID NOT NULL REFERENCES public.identity_account (id) ON DELETE RESTRICT,
                operation VARCHAR(64) COLLATE "C" NOT NULL CHECK (operation ~ '^[a-z][a-z0-9_.]{0,63}$'),
                idempotency_key VARCHAR(128) COLLATE "C" NOT NULL CHECK (idempotency_key ~ '^[A-Za-z0-9._~-]{1,128}$'),
                request_digest BYTEA NOT NULL CHECK (octet_length(request_digest) = 32),
                result_id UUID NOT NULL,
                result_status SMALLINT NOT NULL CHECK (result_status BETWEEN 200 AND 299),
                created_at TIMESTAMPTZ NOT NULL DEFAULT statement_timestamp(),
                PRIMARY KEY (actor_id, operation, idempotency_key)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('LOCK TABLE public.booking_order, public.booking_registration, public.booking_registration_period, public.command_receipt IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed' THEN
                    RAISE EXCEPTION 'Booking rollback requires READ COMMITTED.';
                END IF;
                IF EXISTS (SELECT FROM public.booking_order)
                    OR EXISTS (SELECT FROM public.booking_registration)
                    OR EXISTS (SELECT FROM public.booking_registration_period)
                    OR EXISTS (SELECT FROM public.command_receipt) THEN
                    RAISE EXCEPTION 'Booking history exists; keep the expanded schema.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('DROP TABLE public.command_receipt, public.booking_registration_period, public.booking_registration, public.booking_order');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
