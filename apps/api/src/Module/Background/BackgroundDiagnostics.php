<?php

declare(strict_types=1);

namespace App\Module\Background;

use App\Integration\Messaging\PublishOutcome;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\DTO\DeliveryState;
use Doctrine\DBAL\Connection;

final readonly class BackgroundDiagnostics
{
    public function __construct(private Connection $db)
    {
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $outbox = $this->db->fetchAssociative(<<<'SQL'
            SELECT count(*) FILTER (WHERE published_at IS NULL) AS "unpublished",
                   max(published_at) AS "lastPublishedAt"
            FROM public.background_outbox
            SQL);
        $delivery = $this->db->fetchAssociative(<<<'SQL'
            SELECT count(*) FILTER (WHERE stage = 'processing') AS "processing",
                   count(*) FILTER (WHERE stage = 'retry_wait') AS "retryWaiting",
                   count(*) FILTER (WHERE stage = 'failed') AS "failed",
                   count(*) FILTER (WHERE stage = 'failure_reported') AS "failureReported",
                   max(updated_at) FILTER (WHERE stage = 'completed') AS "lastCompletedAt"
            FROM public.background_delivery
            SQL);
        $reasons = $this->db->fetchAllKeyValue(<<<'SQL'
            SELECT reason, count(*) FROM (
                SELECT CASE WHEN error_code IN (
                    'transient_handler_failure', 'permanent_handler_failure', 'external_outcome_unknown',
                    'lease_expired_outcome_unknown', 'invalid_envelope', 'unsupported_envelope'
                ) THEN error_code ELSE 'other' END AS reason
                FROM public.background_delivery WHERE error_code IS NOT NULL AND stage <> 'completed'
                UNION ALL
                SELECT CASE WHEN error_code IN (
                    'amqp_unroutable', 'amqp_nack', 'amqp_confirm_timeout', 'amqp_transport_error'
                ) THEN error_code ELSE 'other' END
                FROM public.background_outbox WHERE error_code IS NOT NULL AND published_at IS NULL
            ) AS errors GROUP BY reason ORDER BY reason
            SQL);
        if (false === $outbox || false === $delivery) {
            throw new \UnexpectedValueException('Missing background diagnostics.');
        }

        return $outbox + $delivery + ['reasonCounts' => (object) $reasons];
    }

    /** @return list<array{mode: 'original'|'operator_retry', stage: string, code: ?string, queuedAt: string, updatedAt: string}> */
    public function recentFinancialDeliveries(string $kind, string $id): array
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT o.intent_key LIKE 'operator-retry:%' AS operator_retry,
                   COALESCE(d.stage, rejected.stage, CASE WHEN o.published_at IS NULL THEN 'queued' ELSE 'published' END) AS stage,
                   COALESCE(d.error_code, rejected.error_code, o.error_code) AS code, o.created_at,
                   COALESCE(d.updated_at, rejected.updated_at, o.published_at, o.created_at) AS updated_at
            FROM (
                SELECT id, intent_key, created_at, published_at, error_code FROM public.background_outbox
                WHERE message_type = ? AND reference_id = ? AND delivery_intent_id IS NULL
                    AND message_type IN ('payment.create', 'payment.refund')
                ORDER BY created_at DESC, id DESC LIMIT 21
            ) o
            LEFT JOIN public.background_delivery d ON d.intent_id = o.id AND d.consumer = 'payment'
            LEFT JOIN public.background_delivery rejected ON rejected.intent_id = o.id AND rejected.consumer = 'payment:rejected'
            ORDER BY o.created_at DESC, o.id DESC
            SQL, [$kind, $id]);

        return array_map(self::financialDelivery(...), $rows);
    }

    /** @param array<string, mixed> $row
     * @return array{mode: 'original'|'operator_retry', stage: string, code: ?string, queuedAt: string, updatedAt: string}
     */
    private static function financialDelivery(array $row): array
    {
        $stage = $row['stage'];
        $code = $row['code'];
        $publication = \is_string($code) ? PublishOutcome::tryFrom($code) : null;
        if (null !== $code && !(\is_string($code) && null !== DeliveryError::tryFrom($code))
            && (null === $publication || PublishOutcome::Confirmed === $publication)) {
            $code = 'other';
        }
        if (!\is_string($stage) || (!\in_array($stage, ['queued', 'published', 'pending'], true) && null === DeliveryState::tryFrom($stage))) {
            $stage = 'other';
        }
        $queued = $row['created_at'];
        $updated = $row['updated_at'];
        if (!\is_string($queued) || !\is_string($updated)) {
            throw new \UnexpectedValueException('Invalid delivery timestamps.');
        }
        $utc = new \DateTimeZone('UTC');

        return [
            'mode' => true === $row['operator_retry'] ? 'operator_retry' : 'original',
            'stage' => $stage,
            'code' => \is_string($code) ? $code : null,
            'queuedAt' => new \DateTimeImmutable($queued)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'updatedAt' => new \DateTimeImmutable($updated)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
