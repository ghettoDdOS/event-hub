<?php

declare(strict_types=1);

namespace App\Module\Booking;

use Doctrine\DBAL\Connection;

final readonly class BookingDiagnostics
{
    public function __construct(private Connection $db)
    {
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT count(*) AS "overdueHolds",
                   COALESCE(floor(extract(epoch FROM (statement_timestamp() - min(hold_expires_at)))), 0)::bigint AS "expiryLagSeconds"
            FROM public.booking_order WHERE status = 'held' AND hold_expires_at <= statement_timestamp()
            SQL);

        return false === $row ? throw new \UnexpectedValueException('Missing booking diagnostics.') : $row;
    }
}
