<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Background\Repository\Outbox;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class ScheduleBookingExpiry
{
    public function __construct(private Connection $db, private Outbox $outbox)
    {
    }

    public function once(int $limit): int
    {
        if ($limit < 1 || $limit > 100 || $this->db->isTransactionActive()) {
            throw new \InvalidArgumentException('Expiry scheduling requires an independent bounded batch.');
        }

        return $this->db->transactional(function () use ($limit): int {
            $this->db->executeStatement("SET LOCAL lock_timeout = '1s'");
            $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");
            $ids = $this->db->fetchFirstColumn(<<<'SQL'
                INSERT INTO public.booking_expiry_schedule (order_id)
                SELECT booking.id FROM public.booking_order booking
                WHERE booking.status = 'held' AND booking.hold_expires_at <= statement_timestamp()
                  AND NOT EXISTS (SELECT 1 FROM public.booking_expiry_schedule schedule WHERE schedule.order_id = booking.id)
                ORDER BY booking.hold_expires_at, booking.id
                LIMIT ?
                ON CONFLICT DO NOTHING
                RETURNING order_id
                SQL, [$limit], [ParameterType::INTEGER]);
            foreach ($ids as $orderId) {
                if (!\is_string($orderId)) {
                    throw new \UnexpectedValueException('Invalid expiry candidate.');
                }
                $this->outbox->append('booking-expire:'.$orderId, 'booking.expire', 1, $orderId);
            }

            return \count($ids);
        });
    }
}
