<?php

declare(strict_types=1);

namespace App\Module\Background;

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
}
