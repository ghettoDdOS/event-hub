<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Content\EventConditionsProvider;
use App\Module\Content\KnownConditions;
use App\Module\Content\RescheduleIntentReader;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class BookingPayments
{
    public function __construct(private Connection $connection, private EventConditionsProvider $conditions)
    {
    }

    /**
     * @template T
     *
     * @param \Closure(KnownConditions): T $decide
     *
     * @return T
     */
    public function withLockedOrder(string $orderId, \Closure $decide): mixed
    {
        $eventId = $this->connection->fetchOne('SELECT event_id FROM public.booking_order WHERE id = ?', [$orderId]);
        if (!\is_string($eventId)) {
            throw new \UnexpectedValueException('Missing payment order.');
        }

        return $this->conditions->withLocked($eventId, $decide);
    }

    public function hasPayableHold(string $orderId): bool
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Payment eligibility requires the event transaction.');
        }

        return false !== $this->connection->fetchOne("SELECT 1 FROM public.booking_order
            WHERE id = ? AND status = 'held' AND hold_expires_at > clock_timestamp()", [$orderId]);
    }

    public function state(string $orderId): string
    {
        $state = $this->connection->fetchOne('SELECT status FROM public.booking_order WHERE id = ?', [$orderId]);

        return \is_string($state) ? $state : throw new \UnexpectedValueException('Missing payment order state.');
    }

    public function expiryDue(string $orderId): bool
    {
        return false !== $this->connection->fetchOne("SELECT 1 FROM public.booking_order
            WHERE id = ? AND status = 'held' AND hold_expires_at <= statement_timestamp()", [$orderId]);
    }

    public function expireHeldOrder(string $orderId, int $generation): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Hold expiry requires the event transaction.');
        }
        $row = $this->connection->fetchAssociative(<<<'SQL'
            UPDATE public.booking_order SET status = 'expired', expired_at = clock_timestamp()
            WHERE id = ? AND status = 'held' AND hold_expires_at <= statement_timestamp()
            RETURNING expired_at, participant_count
            SQL, [$orderId]);
        if (false === $row || !\is_string($row['expired_at']) || !\is_int($row['participant_count'])) {
            throw new \UnexpectedValueException('Expiry requires a matching due hold.');
        }
        $changed = $this->connection->executeStatement(<<<'SQL'
            WITH expired AS (
                UPDATE public.booking_registration SET status = 'expired', expired_at = ?
                WHERE order_id = ? AND status = 'held' RETURNING id
            )
            UPDATE public.booking_registration_period AS period SET end_generation = ?, ended_at = ?
            FROM expired WHERE period.registration_id = expired.id AND period.source = ? AND period.end_generation IS NULL
            SQL, [$row['expired_at'], $orderId, $generation, $row['expired_at'], RescheduleIntentReader::SOURCE]);
        if ($changed !== $row['participant_count']) {
            throw new \UnexpectedValueException('Expiry requires all original places and open periods.');
        }
    }

    public function confirmHeldOrder(string $orderId): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Payment confirmation requires the event transaction.');
        }
        $order = $this->connection->fetchAssociative(<<<'SQL'
            UPDATE public.booking_order SET status = 'confirmed', confirmed_at = clock_timestamp()
            WHERE id = ? AND status = 'held'
            RETURNING confirmed_at, participant_count
            SQL, [$orderId]);
        if (false === $order || !\is_string($order['confirmed_at']) || !\is_int($order['participant_count'])) {
            throw new \UnexpectedValueException('Payment confirmation requires a matching held group.');
        }
        $updated = $this->connection->executeStatement(<<<'SQL'
            UPDATE public.booking_registration AS registration SET status = 'confirmed', confirmed_at = ?
            WHERE registration.order_id = ? AND registration.status = 'held'
                AND EXISTS (SELECT 1 FROM public.booking_registration_period AS period
                    WHERE period.registration_id = registration.id AND period.end_generation IS NULL)
            SQL, [$order['confirmed_at'], $orderId]);
        if ($updated !== $order['participant_count']) {
            throw new \UnexpectedValueException('Payment confirmation requires all original held places.');
        }
    }

    /** @return 'capacity'|'duplicate'|'start'|null The reason for not restoring the group. */
    public function restoreExpiredOrder(string $orderId, KnownConditions $event): ?string
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Late restoration requires the event transaction.');
        }
        $order = $this->connection->fetchAssociative(<<<'SQL'
            SELECT participant_count, clock_timestamp() AS decided_at
            FROM public.booking_order WHERE id = ? AND event_id = ? AND status = 'expired'
            SQL, [$orderId, $event->eventId]);
        if (false === $order || !\is_int($order['participant_count']) || !\is_string($order['decided_at'])) {
            throw new \UnexpectedValueException('Restoration requires an expired group.');
        }
        if (new \DateTimeImmutable($order['decided_at']) >= $event->startsAt) {
            return 'start';
        }
        $room = $this->connection->fetchOne(<<<'SQL'
            SELECT COUNT(*) <= ?
            FROM public.booking_registration WHERE event_id = ? AND status IN ('held', 'confirmed')
            SQL, [$event->capacity - $order['participant_count'], $event->eventId], [ParameterType::INTEGER, ParameterType::STRING]);
        if (true !== $room) {
            return 'capacity';
        }
        if (false !== $this->connection->fetchOne(<<<'SQL'
            SELECT 1
            FROM public.booking_registration old
            JOIN public.booking_registration active USING (event_id, email_key)
            WHERE old.order_id = ? AND active.status IN ('held', 'confirmed') LIMIT 1
            SQL, [$orderId])) {
            return 'duplicate';
        }

        $this->connection->executeStatement("UPDATE public.booking_order SET status = 'confirmed', confirmed_at = ?
            WHERE id = ? AND status = 'expired'", [$order['decided_at'], $orderId]);
        $updated = $this->connection->executeStatement(<<<'SQL'
            WITH restored AS (
                UPDATE public.booking_registration SET status = 'confirmed', confirmed_at = ?
                WHERE order_id = ? AND status = 'expired' RETURNING id, event_id
            )
            INSERT INTO public.booking_registration_period (registration_id, event_id, source, start_generation, started_at)
            SELECT id, event_id, ?, ?, ? FROM restored
            SQL, [$order['decided_at'], $orderId, RescheduleIntentReader::SOURCE, $event->generation, $order['decided_at']]);
        if ($updated !== $order['participant_count']) {
            throw new \UnexpectedValueException('Restoration requires all original places.');
        }

        return null;
    }
}
