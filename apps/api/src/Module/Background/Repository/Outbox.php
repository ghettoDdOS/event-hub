<?php

declare(strict_types=1);

namespace App\Module\Background\Repository;

use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\OutboxClaim;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class Outbox
{
    private const int MAX_BATCH_SIZE = 100;
    private const string CURRENT_CLAIM = <<<'SQL'
        id = :id AND lease_owner = :owner AND fencing_token = :token
            AND published_at IS NULL AND lease_expires_at > statement_timestamp()
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    public function append(
        string $intentKey,
        string $messageType,
        int $schemaVersion,
        string $referenceId,
        ?\DateTimeImmutable $availableAt = null,
    ): string {
        return $this->insert($intentKey, $messageType, $schemaVersion, $referenceId, $availableAt);
    }

    public function appendRetry(DeliveryClaim $claim, BackgroundMessage $message, \DateTimeImmutable $availableAt): void
    {
        if ($claim->intentId !== $message->intentId) {
            throw new \LogicException('The retry must preserve the claimed message identity.');
        }
        $this->insert(
            sprintf('background-retry:%s:%s:%d', $claim->consumer, $claim->intentId, $claim->attempt),
            $message->type,
            $message->schemaVersion,
            $message->referenceId,
            $availableAt,
            $message->intentId,
        );
    }

    /**
     * The caller serializes requests by the original operation row. The old
     * delivery retains its error, fencing token and exhausted attempt budget.
     */
    public function repeatFailed(string $consumer, string $originalIntentKey): ?string
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('An operator retry requires the operation transaction.');
        }
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT original.id, original.message_type, original.schema_version, original.reference_id
            FROM public.background_outbox original
            JOIN public.background_delivery first ON first.intent_id = original.id AND first.consumer = :consumer
            WHERE original.intent_key = :key
                AND first.stage IN ('failed', 'failure_reported')
                AND first.error_code IN ('transient_handler_failure', 'external_outcome_unknown', 'lease_expired_outcome_unknown')
                AND NOT EXISTS (
                    SELECT FROM public.background_outbox repeat
                    LEFT JOIN public.background_delivery d ON d.intent_id = repeat.id AND d.consumer = :consumer
                    WHERE repeat.intent_key LIKE ('operator-retry:' || original.id::text || ':%')
                        AND (d.stage IN ('failed', 'failure_reported')
                             AND d.error_code IN ('transient_handler_failure', 'external_outcome_unknown', 'lease_expired_outcome_unknown')) IS NOT TRUE
                )
            SQL, ['key' => $originalIntentKey, 'consumer' => $consumer]);
        if (false === $row) {
            return null;
        }
        if (!\is_string($row['id']) || !\is_string($row['message_type']) || !\is_int($row['schema_version']) || !\is_string($row['reference_id'])) {
            throw new \UnexpectedValueException('Invalid original delivery.');
        }

        return $this->append('operator-retry:'.$row['id'].':'.bin2hex(random_bytes(16)), $row['message_type'], $row['schema_version'], $row['reference_id']);
    }

    private function insert(
        string $intentKey,
        string $messageType,
        int $schemaVersion,
        string $referenceId,
        ?\DateTimeImmutable $availableAt,
        ?string $deliveryIntentId = null,
    ): string {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Appending to the outbox requires an active business transaction.');
        }

        $id = $this->connection->fetchOne(<<<'SQL'
            INSERT INTO public.background_outbox (intent_key, message_type, schema_version, reference_id, available_at, delivery_intent_id)
            VALUES (:intent_key, :message_type, :schema_version, :reference_id, COALESCE(CAST(:available_at AS TIMESTAMPTZ), CURRENT_TIMESTAMP), :delivery_intent_id)
            RETURNING id
            SQL, [
            'intent_key' => $intentKey,
            'message_type' => $messageType,
            'schema_version' => $schemaVersion,
            'reference_id' => $referenceId,
            'available_at' => $availableAt?->format('Y-m-d H:i:s.uP'),
            'delivery_intent_id' => $deliveryIntentId,
        ], ['schema_version' => ParameterType::INTEGER]);
        if (!\is_string($id)) {
            throw new \UnexpectedValueException('Invalid outbox identifier.');
        }

        return $id;
    }

    /** @return list<OutboxClaim> */
    public function claim(string $leaseOwner, int $limit, int $leaseSeconds): array
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Outbox claims must commit outside a caller transaction.');
        }
        if ('' === $leaseOwner || $limit < 1 || $limit > self::MAX_BATCH_SIZE || $leaseSeconds < 1) {
            throw new \InvalidArgumentException('Invalid outbox claim options.');
        }

        return $this->connection->transactional(static function (Connection $connection) use ($leaseOwner, $limit, $leaseSeconds): array {
            $rows = $connection->fetchAllAssociative(<<<'SQL'
                WITH candidates AS (
                    SELECT id
                    FROM public.background_outbox
                    WHERE published_at IS NULL AND available_at <= statement_timestamp()
                        AND (lease_expires_at IS NULL OR lease_expires_at <= statement_timestamp())
                    ORDER BY available_at, id
                    LIMIT :batch_limit
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE public.background_outbox AS intent
                SET lease_owner = :lease_owner,
                    lease_expires_at = statement_timestamp() + make_interval(secs => :lease_seconds),
                    fencing_token = intent.fencing_token + 1,
                    attempts = intent.attempts + 1
                FROM candidates
                WHERE intent.id = candidates.id
                RETURNING intent.id, intent.message_type, intent.schema_version, intent.reference_id, intent.fencing_token, intent.delivery_intent_id
                SQL, [
                'batch_limit' => $limit,
                'lease_owner' => $leaseOwner,
                'lease_seconds' => $leaseSeconds,
            ], [
                'batch_limit' => ParameterType::INTEGER,
                'lease_seconds' => ParameterType::INTEGER,
            ]);

            $claims = [];
            foreach ($rows as $row) {
                if (!\is_string($row['id']) || !\is_string($row['message_type']) || !\is_int($row['schema_version'])
                    || !\is_string($row['reference_id']) || !\is_int($row['fencing_token'])
                    || (null !== $row['delivery_intent_id'] && !\is_string($row['delivery_intent_id']))) {
                    throw new \UnexpectedValueException('Invalid outbox claim row.');
                }

                $claims[] = new OutboxClaim($row['id'], $row['message_type'], $row['schema_version'], $row['reference_id'], $leaseOwner, $row['fencing_token'], $row['delivery_intent_id']);
            }

            return $claims;
        });
    }

    public function ownsClaim(OutboxClaim $claim): bool
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Outbox publishing must run outside a caller transaction.');
        }

        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM public.background_outbox WHERE '.self::CURRENT_CLAIM,
            $this->claimParameters($claim),
        );
    }

    public function markPublished(OutboxClaim $claim): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE public.background_outbox SET published_at = statement_timestamp(), lease_owner = NULL, lease_expires_at = NULL, error_code = NULL WHERE '.self::CURRENT_CLAIM,
            $this->claimParameters($claim),
        );
    }

    public function recordPublishError(OutboxClaim $claim, string $code): void
    {
        $this->connection->executeStatement(
            'UPDATE public.background_outbox SET error_code = :code WHERE '.self::CURRENT_CLAIM,
            $this->claimParameters($claim) + ['code' => $code],
        );
    }

    /** @return array{id: string, owner: string, token: int} */
    private function claimParameters(OutboxClaim $claim): array
    {
        return ['id' => $claim->id, 'owner' => $claim->leaseOwner, 'token' => $claim->fencingToken];
    }
}
