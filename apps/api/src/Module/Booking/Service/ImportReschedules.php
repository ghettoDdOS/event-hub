<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Background\Repository\Outbox;
use App\Module\Content\RescheduleCursor;
use App\Module\Content\RescheduleIntentReader;
use Doctrine\DBAL\Connection;

final readonly class ImportReschedules
{
    public function __construct(
        private Connection $connection,
        private RescheduleIntentReader $reader,
        private Outbox $outbox,
    ) {
    }

    public function once(int $limit): int
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Import must commit outside a caller transaction.');
        }

        return $this->connection->transactional(function () use ($limit): int {
            $this->connection->executeStatement("SET LOCAL lock_timeout = '1s'");
            $last = $this->connection->fetchAssociative(<<<'SQL'
                SELECT generation, event_id
                FROM public.booking_reschedule_receipt
                WHERE source = ?
                ORDER BY generation DESC, event_id DESC
                LIMIT 1
                SQL, [RescheduleIntentReader::SOURCE]);
            $cursor = null;
            if (false !== $last) {
                if (!\is_int($last['generation']) || !\is_string($last['event_id'])) {
                    throw new \UnexpectedValueException('Invalid stored import cursor.');
                }
                $cursor = new RescheduleCursor($last['generation'], $last['event_id']);
            }

            // Receipts advance the cursor only when the entire ordered batch commits.
            $imported = 0;
            foreach ($this->reader->read($cursor, $limit)->items as $intent) {
                $id = $this->connection->fetchOne(<<<'SQL'
                    INSERT INTO public.booking_reschedule_receipt (source, generation, event_id, previous_start, new_start)
                    VALUES (?, ?, ?, ?, ?)
                    ON CONFLICT (source, generation, event_id) DO NOTHING
                    RETURNING id
                    SQL, [$intent->source, $intent->generation, $intent->eventId,
                    $intent->previousStart->format('Y-m-d H:i:s.uP'), $intent->newStart->format('Y-m-d H:i:s.uP')]);
                if (false === $id) {
                    continue;
                }
                if (!\is_string($id)) {
                    throw new \UnexpectedValueException('Invalid reschedule receipt ID.');
                }
                $this->outbox->append("booking-reschedule:{$intent->source}:{$intent->generation}:{$intent->eventId}", 'booking.reschedule', 1, $id);
                ++$imported;
            }

            return $imported;
        });
    }
}
