<?php

declare(strict_types=1);

namespace App\Module\Background\Repository;

use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\DTO\DeliveryState;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class Delivery
{
    private const array RETRY_SECONDS = [1, 5, 15, 60, 300];
    private const string CURRENT_CLAIM = <<<'SQL'
        consumer = :consumer AND intent_id = :id AND lease_owner = :owner AND fencing_token = :token
            AND stage = 'processing' AND lease_expires_at > clock_timestamp()
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    public function claim(string $consumer, string $intentId, string $owner, int $leaseSeconds): DeliveryClaim|DeliveryState
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Delivery claims must commit before handling the message.');
        }
        if ('' === $consumer || '' === $owner || $leaseSeconds < 1) {
            throw new \InvalidArgumentException('Invalid delivery claim options.');
        }

        return $this->connection->transactional(static function (Connection $connection) use ($consumer, $intentId, $owner, $leaseSeconds): DeliveryClaim|DeliveryState {
            $identity = ['consumer' => $consumer, 'id' => $intentId];
            $connection->executeStatement(
                'INSERT INTO public.background_delivery (consumer, intent_id) VALUES (:consumer, :id) ON CONFLICT DO NOTHING',
                $identity,
            );
            $row = $connection->fetchAssociative(<<<'SQL'
                UPDATE public.background_delivery
                SET stage = 'processing', attempts = attempts + 1, updated_at = clock_timestamp(),
                    lease_owner = :owner, lease_expires_at = clock_timestamp() + make_interval(secs => :seconds),
                    fencing_token = fencing_token + 1
                WHERE consumer = :consumer AND intent_id = :id
                    AND attempts < :attempt_limit
                    AND (stage = 'pending'
                        OR (stage = 'retry_wait' AND next_attempt_at <= clock_timestamp())
                        OR (stage = 'processing' AND lease_expires_at <= clock_timestamp()))
                RETURNING fencing_token, attempts
                SQL, $identity + ['owner' => $owner, 'seconds' => $leaseSeconds, 'attempt_limit' => \count(self::RETRY_SECONDS) + 1],
                ['seconds' => ParameterType::INTEGER]);
            if (false !== $row) {
                if (!\is_int($row['fencing_token']) || !\is_int($row['attempts'])) {
                    throw new \UnexpectedValueException('Invalid delivery claim row.');
                }

                return new DeliveryClaim($consumer, $intentId, $owner, $row['fencing_token'], $row['attempts']);
            }

            $connection->executeStatement(<<<'SQL'
                UPDATE public.background_delivery
                SET stage = 'failed', error_code = :code, updated_at = clock_timestamp(),
                    lease_owner = NULL, lease_expires_at = NULL, next_attempt_at = NULL
                WHERE consumer = :consumer AND intent_id = :id AND stage = 'processing'
                    AND attempts >= :attempt_limit AND lease_expires_at <= clock_timestamp()
                SQL, $identity + ['code' => DeliveryError::LeaseExpired->value, 'attempt_limit' => \count(self::RETRY_SECONDS) + 1]);
            $stage = $connection->fetchOne('SELECT stage FROM public.background_delivery WHERE consumer = :consumer AND intent_id = :id', $identity);

            return \is_string($stage) ? DeliveryState::from($stage) : throw new \UnexpectedValueException('Invalid delivery stage.');
        });
    }

    /**
     * The caller owns the business transaction, including Content::withLocked for Booking.
     * A savepoint protects the local effect if ownership expires during the callback.
     *
     * @param \Closure(): void $effect
     */
    public function complete(DeliveryClaim $claim, \Closure $effect): bool
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Delivery completion requires the business transaction.');
        }

        return $this->connection->transactional(function (Connection $connection) use ($claim, $effect): bool {
            $parameters = $this->parameters($claim);
            if (!$this->lockCurrentClaim($claim)) {
                return false;
            }

            $effect();
            if (1 !== $connection->executeStatement(
                "UPDATE public.background_delivery SET stage = 'completed', updated_at = clock_timestamp(),
                    lease_owner = NULL, lease_expires_at = NULL, error_code = NULL, next_attempt_at = NULL WHERE ".self::CURRENT_CLAIM,
                $parameters,
            )) {
                throw new \RuntimeException('Delivery lease expired during the database effect.');
            }

            return true;
        });
    }

    /**
     * Return the exact due time for the outbox retry or the resulting delivery state.
     * A retry outbox row must be inserted before the caller commits.
     */
    public function recordError(DeliveryClaim $claim, DeliveryError $error): \DateTimeImmutable|DeliveryState
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Delivery failure must be committed with any retry intention.');
        }
        if (!$this->lockCurrentClaim($claim)) {
            return DeliveryState::Processing;
        }
        $baseSeconds = DeliveryError::Permanent === $error ? null : (self::RETRY_SECONDS[$claim->attempt - 1] ?? null);
        $delayMs = null === $baseSeconds ? null : $baseSeconds * 1000 + random_int(0, $baseSeconds * 200);
        $row = $this->connection->fetchAssociative(
            'UPDATE public.background_delivery
            SET stage = :stage, error_code = :code, updated_at = statement_timestamp(),
                lease_owner = NULL, lease_expires_at = NULL,
                next_attempt_at = statement_timestamp() + CAST(:delay AS INTEGER) * INTERVAL \'1 millisecond\'
            WHERE '.self::CURRENT_CLAIM.' RETURNING next_attempt_at',
            $this->parameters($claim) + [
                'stage' => null === $delayMs ? DeliveryState::Failed->value : DeliveryState::RetryWait->value,
                'code' => $error->value,
                'delay' => $delayMs,
            ],
        );
        if (false === $row) {
            return DeliveryState::Processing;
        }

        return \is_string($row['next_attempt_at']) ? new \DateTimeImmutable($row['next_attempt_at']) : DeliveryState::Failed;
    }

    public function state(string $consumer, string $intentId): DeliveryState
    {
        $stage = $this->connection->fetchOne(
            'SELECT stage FROM public.background_delivery WHERE consumer = ? AND intent_id = ?',
            [$consumer, $intentId],
        );

        return \is_string($stage) ? DeliveryState::from($stage) : throw new \UnexpectedValueException('Invalid delivery stage.');
    }

    /** @phpstan-impure */
    public function ownsClaim(DeliveryClaim $claim): bool
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('External delivery must run outside a caller transaction.');
        }

        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM public.background_delivery WHERE '.self::CURRENT_CLAIM,
            $this->parameters($claim),
        );
    }

    public function rejectEnvelope(string $consumer, ?string $intentId, DeliveryError $error): string
    {
        if (!\in_array($error, [DeliveryError::InvalidEnvelope, DeliveryError::UnsupportedEnvelope], true)) {
            throw new \InvalidArgumentException('Only validation errors can quarantine an envelope.');
        }
        $id = $this->connection->fetchOne(<<<'SQL'
            INSERT INTO public.background_delivery (consumer, intent_id, stage, attempts, error_code)
            VALUES (:consumer, COALESCE(CAST(:id AS UUID), gen_random_uuid()), 'failed', 1, :code)
            ON CONFLICT DO NOTHING
            RETURNING intent_id
            SQL, ['consumer' => $consumer, 'id' => $intentId, 'code' => $error->value]);

        return (\is_string($id) ? $id : $intentId) ?? throw new \UnexpectedValueException('Missing rejected envelope identifier.');
    }

    public function failure(string $consumer, string $intentId): ?DeliveryError
    {
        $code = $this->connection->fetchOne(
            "SELECT error_code FROM public.background_delivery WHERE consumer = ? AND intent_id = ? AND stage = 'failed'",
            [$consumer, $intentId],
        );

        return \is_string($code) ? DeliveryError::from($code) : null;
    }

    public function markFailureReported(string $consumer, string $intentId): void
    {
        $this->connection->executeStatement(
            "UPDATE public.background_delivery SET stage = 'failure_reported', updated_at = clock_timestamp()
                WHERE consumer = ? AND intent_id = ? AND stage = 'failed'",
            [$consumer, $intentId],
        );
    }

    public function lockCurrentClaim(DeliveryClaim $claim): bool
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Locking a delivery claim requires an active transaction.');
        }
        $parameters = $this->parameters($claim);
        if (false === $this->connection->fetchOne('SELECT 1 FROM public.background_delivery WHERE '.self::CURRENT_CLAIM.' FOR UPDATE', $parameters)) {
            return false;
        }

        // The lease can expire while another transaction holds the row lock.
        return false !== $this->connection->fetchOne('SELECT 1 FROM public.background_delivery WHERE '.self::CURRENT_CLAIM, $parameters);
    }

    /** @return array{consumer: string, id: string, owner: string, token: int} */
    private function parameters(DeliveryClaim $claim): array
    {
        return ['consumer' => $claim->consumer, 'id' => $claim->intentId, 'owner' => $claim->owner, 'token' => $claim->fencingToken];
    }
}
