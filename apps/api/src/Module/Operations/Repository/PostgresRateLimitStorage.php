<?php

declare(strict_types=1);

namespace App\Module\Operations\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Policy\Window;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

final readonly class PostgresRateLimitStorage implements StorageInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function save(LimiterStateInterface $limiterState): void
    {
        $ttl = $limiterState->getExpirationTime();
        if (!$limiterState instanceof Window || null === $ttl || $ttl < 1) {
            throw new \LogicException('Expected a bounded fixed-window state.');
        }
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO public.api_rate_limit (bucket_key, state, expires_at)
            VALUES (:key, decode(:state, 'base64'), statement_timestamp() + make_interval(secs => :ttl))
            ON CONFLICT (bucket_key) DO UPDATE SET state = EXCLUDED.state, expires_at = EXCLUDED.expires_at
            SQL, [
            'key' => $limiterState->getId(),
            'state' => base64_encode(serialize($limiterState)),
            'ttl' => $ttl,
        ], ['ttl' => ParameterType::INTEGER]);
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        $state = $this->connection->fetchOne(
            "SELECT encode(state, 'base64') FROM public.api_rate_limit WHERE bucket_key = ? AND expires_at > statement_timestamp()",
            [$limiterStateId],
        );
        if (false === $state) {
            return null;
        }
        $serialized = \is_string($state) ? base64_decode($state, true) : false;
        $window = false === $serialized ? null : unserialize($serialized, ['allowed_classes' => [Window::class]]);
        if (!$window instanceof Window || $limiterStateId !== $window->getId()) {
            throw new \UnexpectedValueException('Invalid persisted rate-limit state.');
        }

        return $window;
    }

    public function delete(string $limiterStateId): void
    {
        $this->connection->executeStatement('DELETE FROM public.api_rate_limit WHERE bucket_key = ?', [$limiterStateId]);
    }

    public function pruneExpired(int $limit): int
    {
        return (int) $this->connection->executeStatement(<<<'SQL'
            WITH expired AS (
                SELECT bucket_key FROM public.api_rate_limit
                WHERE expires_at <= statement_timestamp()
                ORDER BY expires_at, bucket_key LIMIT :limit
                FOR UPDATE SKIP LOCKED
            )
            DELETE FROM public.api_rate_limit AS bucket USING expired
            WHERE bucket.bucket_key = expired.bucket_key
            SQL, ['limit' => $limit], ['limit' => ParameterType::INTEGER]);
    }
}
