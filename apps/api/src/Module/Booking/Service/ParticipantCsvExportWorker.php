<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use App\Module\Booking\DTO\BookingRejected;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;

final readonly class ParticipantCsvExportWorker
{
    private const string TYPE = 'participant.csv_export';

    public function __construct(
        private Connection $db,
        private Delivery $delivery,
        private ParticipantCsvExportAccess $access,
        private ParticipantCsvSnapshot $snapshot,
        private ParticipantCsvStorage $storage,
    ) {
    }

    /** @return array<string, \Closure(BackgroundMessage, DeliveryClaim): ?DeliveryError> */
    public function handlers(): array
    {
        return [self::TYPE.':1' => $this->handle(...)];
    }

    public function handle(BackgroundMessage $message, DeliveryClaim $claim): ?DeliveryError
    {
        if ($this->db->isTransactionActive()) {
            throw new \LogicException('Participant CSV processing requires an independent transaction.');
        }
        if ('jobs' !== $claim->consumer || $claim->intentId !== $message->intentId
            || self::TYPE !== $message->type || 1 !== $message->schemaVersion) {
            return DeliveryError::Permanent;
        }
        try {
            return $this->db->transactional(function () use ($message, $claim): ?DeliveryError {
                $this->db->executeStatement("SET LOCAL lock_timeout = '1s'");
                $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");
                if (!$this->delivery->lockCurrentClaim($claim)) {
                    return null;
                }
                $row = $this->db->fetchAssociative(<<<'SQL'
                    SELECT e.actor_id, e.event_id, e.filter_status, e.status
                    FROM public.participant_csv_export e JOIN public.background_outbox o ON o.reference_id = e.id
                    WHERE e.id = ? AND o.id = ? AND o.message_type = ? AND o.schema_version = 1
                    FOR UPDATE OF e
                    SQL, [$message->referenceId, $message->intentId, self::TYPE]);
                if (false === $row || !\is_string($row['actor_id']) || !\is_string($row['event_id'])
                    || (null !== $row['filter_status'] && !\is_string($row['filter_status']))) {
                    return DeliveryError::Permanent;
                }
                $this->delivery->complete($claim, function () use ($row, $message): void {
                    if ('preparing' !== $row['status']) {
                        return;
                    }
                    try {
                        $this->access->authorizeOwner($row['actor_id'], $row['event_id']);
                        $csv = $this->snapshot->generate($row['event_id'], $row['filter_status']);
                    } catch (BookingRejected $error) {
                        if ('CMS_ASSIGNMENT_UNAVAILABLE' === $error->getMessage()) {
                            throw $error;
                        }
                        $code = 'EXPORT_TOO_LARGE' === $error->getMessage() ? 'EXPORT_TOO_LARGE' : 'EXPORT_ACCESS_REVOKED';
                        $this->db->executeStatement("UPDATE public.participant_csv_export SET status = 'failed', failure_code = ? WHERE id = ?", [$code, $message->referenceId]);

                        return;
                    }
                    // A rolled-back commit can leave an orphan, never a downloadable partial artifact.
                    $key = $this->storage->publish($csv);
                    $this->db->executeStatement(<<<'SQL'
                        UPDATE public.participant_csv_export
                        SET status = 'ready', artifact_key = ?, ready_at = statement_timestamp(),
                            expires_at = statement_timestamp() + INTERVAL '24 hours'
                        WHERE id = ?
                        SQL, [$key, $message->referenceId]);
                });

                return null;
            });
        } catch (DriverException|\RuntimeException) {
            return DeliveryError::Retryable;
        }
    }
}
