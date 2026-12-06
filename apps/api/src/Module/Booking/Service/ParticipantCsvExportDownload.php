<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Booking\DTO\BookingRejected;
use App\Module\Identity\AccountPrincipal;
use App\Module\Operations\OperationsAudit;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final readonly class ParticipantCsvExportDownload
{
    public function __construct(
        private Connection $db,
        private ParticipantCsvExportAccess $access,
        private ParticipantCsvStorage $storage,
        private OperationsAudit $audit,
        private ClockInterface $clock,
    ) {
    }

    /** @return resource */
    public function open(AccountPrincipal $actor, string $eventId, string $exportId, string $requestId)
    {
        foreach (['INVALID_EVENT_ID' => $eventId, 'INVALID_EXPORT_ID' => $exportId] as $code => $id) {
            if (1 !== preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id)) {
                throw new BookingRejected($code);
            }
        }
        $this->access->authorize($actor, $eventId);
        $stream = null;
        try {
            return $this->db->transactional(function () use ($actor, $eventId, $exportId, $requestId, &$stream) {
                $this->db->executeStatement("SET LOCAL lock_timeout = '1s'");
                $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");
                $row = $this->db->fetchAssociative(<<<'SQL'
                    SELECT status, filter_status, artifact_key, expires_at FROM public.participant_csv_export
                    WHERE id = ? AND actor_id = ? AND event_id = ? FOR UPDATE
                    SQL, [$exportId, $actor->id, $eventId]);
                if (false === $row) {
                    throw new BookingRejected('EXPORT_NOT_FOUND');
                }
                if ('expired' === $row['status'] || (\is_string($row['expires_at']) && $this->clock->now() >= new \DateTimeImmutable($row['expires_at']))) {
                    throw new BookingRejected('EXPORT_EXPIRED');
                }
                if ('ready' !== $row['status']) {
                    throw new BookingRejected('EXPORT_NOT_READY');
                }
                if (!\is_string($row['artifact_key']) || !\is_string($row['expires_at'])) {
                    throw new BookingRejected('EXPORT_FILE_UNAVAILABLE');
                }
                $stream = $this->storage->open($row['artifact_key']);
                if ($this->clock->now() >= new \DateTimeImmutable($row['expires_at'])) {
                    throw new BookingRejected('EXPORT_EXPIRED');
                }
                $filter = \is_string($row['filter_status']) ? $row['filter_status'] : 'all';
                $this->audit->append($actor->id, $eventId, 'participant.csv_export.download', 'status:'.$filter, 'allowed', $requestId);

                return $stream;
            });
        } catch (\Throwable $error) {
            if (\is_resource($stream)) {
                fclose($stream);
            }
            throw $error;
        }
    }
}
