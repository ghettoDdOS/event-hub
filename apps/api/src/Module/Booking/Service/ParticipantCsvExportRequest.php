<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Background\Repository\Outbox;
use App\Module\Booking\DTO\BookingRejected;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\UnknownEvent;
use App\Module\Identity\AccountPrincipal;
use App\Module\Operations\OperationsAudit;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Psr\Clock\ClockInterface;

final readonly class ParticipantCsvExportRequest
{
    private const string OPERATION = 'participant.csv_export.create';
    private const string MESSAGE_TYPE = 'participant.csv_export';
    private const string ID = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';

    public function __construct(
        private Connection $db,
        private EventConditionsProvider $conditions,
        private ParticipantCsvExportAccess $access,
        private Outbox $outbox,
        private OperationsAudit $audit,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string, mixed> */
    public function state(AccountPrincipal $actor, string $eventId, string $exportId): array
    {
        if (1 !== preg_match('/\A'.self::ID.'\z/', $eventId)) {
            throw new BookingRejected('INVALID_EVENT_ID');
        }
        if (1 !== preg_match('/\A'.self::ID.'\z/', $exportId)) {
            throw new BookingRejected('INVALID_EXPORT_ID');
        }
        $this->access->authorize($actor, $eventId);
        $row = $this->db->fetchAssociative(
            'SELECT * FROM public.participant_csv_export WHERE id = ? AND event_id = ? AND actor_id = ?',
            [$exportId, $eventId, $actor->id],
        );

        return false === $row ? throw new BookingRejected('EXPORT_NOT_FOUND') : $this->response($row);
    }

    /** @param array<array-key, mixed> $input
     * @return array<string, mixed>
     */
    public function create(AccountPrincipal $actor, string $eventId, array $input, string $key, string $requestId): array
    {
        if (1 !== preg_match('/\A'.self::ID.'\z/', $eventId)) {
            throw new BookingRejected('INVALID_EVENT_ID');
        }
        if (1 !== preg_match('/\A[A-Za-z0-9._~-]{1,128}\z/', $key)) {
            throw new BookingRejected('INVALID_IDEMPOTENCY_KEY');
        }
        if ([] !== array_diff(array_keys($input), ['status'])) {
            throw new BookingRejected('VALIDATION_FAILED', 'body');
        }
        if (!\array_key_exists('status', $input)
            || (null !== $input['status'] && (!\is_string($input['status'])
                || !\in_array($input['status'], ['held', 'confirmed', 'expired', 'cancelled'], true)))) {
            throw new BookingRejected('VALIDATION_FAILED', 'status');
        }
        $status = $input['status'];
        $digest = hash('sha256', json_encode([$eventId, $status], \JSON_THROW_ON_ERROR));

        $this->access->authorize($actor, $eventId);

        try {
            $this->conditions->known($eventId);
        } catch (UnknownEvent) {
            throw new BookingRejected('EVENT_NOT_FOUND');
        }

        return $this->db->transactional(function () use ($actor, $eventId, $status, $key, $digest, $requestId): array {
            $this->db->executeStatement("SET LOCAL lock_timeout = '1s'");
            $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");
            try {
                $id = $this->db->fetchOne(<<<'SQL'
                    INSERT INTO public.command_receipt (actor_id, operation, idempotency_key, request_digest, result_id, result_status)
                    VALUES (?, ?, ?, decode(?, 'hex'), gen_random_uuid(), 202)
                    ON CONFLICT (actor_id, operation, idempotency_key) DO NOTHING
                    RETURNING result_id
                    SQL, [$actor->id, self::OPERATION, $key, $digest]);
            } catch (DriverException $error) {
                if ('55P03' === $error->getSQLState()) {
                    throw new BookingRejected('COMMAND_IN_PROGRESS');
                }
                throw $error;
            }

            if (false === $id) {
                $row = $this->db->fetchAssociative(<<<'SQL'
                    SELECT encode(r.request_digest, 'hex') AS digest, e.*
                    FROM public.command_receipt r
                    JOIN public.participant_csv_export e ON e.id = r.result_id AND e.actor_id = r.actor_id
                    WHERE r.actor_id = ? AND r.operation = ? AND r.idempotency_key = ?
                    SQL, [$actor->id, self::OPERATION, $key]);
                if (false === $row || !\is_string($row['digest']) || !hash_equals($row['digest'], $digest)) {
                    throw new BookingRejected('IDEMPOTENCY_KEY_REUSED');
                }

                return $this->response($row);
            }
            if (!\is_string($id)) {
                throw new \UnexpectedValueException('Invalid participant export identifier.');
            }

            $this->db->executeStatement(<<<'SQL'
                INSERT INTO public.participant_csv_export (id, actor_id, event_id, filter_status, request_digest)
                VALUES (?, ?, ?, ?, decode(?, 'hex'))
                SQL, [$id, $actor->id, $eventId, $status, $digest]);

            $this->outbox->append('participant-csv-export:'.$id, self::MESSAGE_TYPE, 1, $id);
            $this->audit->append($actor->id, $eventId, 'participant.csv_export.create', 'status:'.($status ?? 'all'), 'accepted', $requestId);
            $row = $this->db->fetchAssociative('SELECT * FROM public.participant_csv_export WHERE id = ?', [$id]);
            if (false === $row) {
                throw new \UnexpectedValueException('Missing participant export request.');
            }

            return $this->response($row);
        });
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function response(array $row): array
    {
        $filterStatus = $row['filter_status'] ?? null;
        if (!\is_string($row['id'] ?? null) || !\is_string($row['event_id'] ?? null)
            || !\is_string($row['status'] ?? null) || !\in_array($row['status'], ['preparing', 'ready', 'failed', 'expired'], true)
            || (null !== $filterStatus && !\is_string($filterStatus))
            || !\is_string($row['created_at'] ?? null)) {
            throw new \UnexpectedValueException('Invalid participant export request.');
        }

        $status = $row['status'];
        if ('preparing' === $status && false !== $this->db->fetchOne(<<<'SQL'
            SELECT 1 FROM public.background_delivery d JOIN public.background_outbox o ON o.id = d.intent_id
            WHERE o.intent_key = ? AND o.message_type = 'participant.csv_export' AND d.consumer = 'jobs'
                AND d.stage IN ('failed', 'failure_reported')
            SQL, ['participant-csv-export:'.$row['id']])) {
            $status = 'failed';
        }
        $expiresAt = self::instant($row['expires_at'] ?? null);
        if ('ready' === $status && \is_string($row['expires_at'] ?? null) && $this->clock->now() >= new \DateTimeImmutable($row['expires_at'])) {
            $status = 'expired';
        }

        return [
            'exportId' => $row['id'],
            'eventId' => $row['event_id'],
            'status' => $status,
            'filterStatus' => $filterStatus,
            'createdAt' => self::instant($row['created_at']),
            'readyAt' => self::instant($row['ready_at'] ?? null),
            'expiresAt' => self::instant($row['expires_at'] ?? null),
            'downloadAvailable' => 'ready' === $status && null !== $expiresAt && \is_string($row['artifact_key'] ?? null),
            'failureCode' => 'failed' === $status ? ($row['failure_code'] ?? 'EXPORT_PROCESSING_FAILED') : null,
        ];
    }

    private static function instant(mixed $value): ?string
    {
        return null === $value ? null : (new \DateTimeImmutable(
            \is_string($value) ? $value : throw new \UnexpectedValueException('Invalid participant export timestamp.'),
        ))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
