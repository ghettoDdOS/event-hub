<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\Service\AccountAccess;
use Doctrine\DBAL\Connection;

final readonly class BookingAccess
{
    private const string EVENT_ID = '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/';
    private const array NO_ACCESS = ['owner' => false, 'attendee' => false];

    public function __construct(private Connection $db, private AccountAccess $accounts)
    {
    }

    /** @return array{owner: bool, attendee: bool} */
    public function eventAccess(string $eventId, ?AccountPrincipal $viewer, \DateTimeImmutable $now): array
    {
        if (null === $viewer || 1 !== preg_match(self::EVENT_ID, $eventId)) {
            return self::NO_ACCESS;
        }
        $identity = $this->accounts->currentEmailIdentity($viewer);
        if (null === $identity) {
            return self::NO_ACCESS;
        }

        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT coalesce(bool_or(o.owner_id = :viewer), false) AS owner,
                   coalesce(bool_or(r.email_key = :email), false) AS attendee
            FROM public.booking_registration r
            JOIN public.booking_order o ON o.id = r.order_id
            WHERE r.event_id = :event AND (o.owner_id = :viewer OR r.email_key = :email)
              AND r.status = o.status
              AND (r.status = 'confirmed' OR (r.status = 'held' AND o.hold_expires_at > :now))
            SQL, ['viewer' => $viewer->id, 'email' => $identity['verifiedEmailKey'], 'event' => $eventId, 'now' => $now->format('Y-m-d H:i:s.uP')]);
        if (false === $row || !\is_bool($row['owner']) || !\is_bool($row['attendee'])) {
            throw new \UnexpectedValueException('Invalid booking access result.');
        }

        return ['owner' => $row['owner'], 'attendee' => $row['attendee']];
    }

    /**
     * Counts seats not yet released by a committed transition, not display access.
     *
     * @param list<string> $eventIds
     *
     * @return array<string, int>
     */
    public function occupiedSeats(array $eventIds): array
    {
        if (\count($eventIds) > 100) {
            throw new \InvalidArgumentException('Invalid booking count batch size.');
        }
        if ([] === $eventIds) {
            return [];
        }
        foreach ($eventIds as $eventId) {
            if (1 !== preg_match(self::EVENT_ID, $eventId)) {
                throw new \InvalidArgumentException('Invalid booking event identifier.');
            }
        }

        $counts = array_fill_keys($eventIds, 0);
        $rows = $this->db->fetchAllAssociative("SELECT event_id, count(*) AS used FROM public.booking_registration
            WHERE status IN ('held', 'confirmed') AND event_id IN (".implode(',', array_fill(0, \count($eventIds), '?')).') GROUP BY event_id', $eventIds);
        foreach ($rows as $row) {
            if (!\is_string($row['event_id']) || !\is_int($row['used'])) {
                throw new \UnexpectedValueException('Invalid occupied seat count.');
            }
            $counts[$row['event_id']] = $row['used'];
        }

        return $counts;
    }
}
