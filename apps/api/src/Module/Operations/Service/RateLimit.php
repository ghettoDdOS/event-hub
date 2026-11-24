<?php

declare(strict_types=1);

namespace App\Module\Operations\Service;

use App\Module\Operations\Repository\PostgresRateLimitStorage;
use Doctrine\DBAL\Connection;
use Symfony\Component\RateLimiter\RateLimit as RateDecision;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final readonly class RateLimit
{
    public function __construct(private Connection $connection, private PostgresRateLimitStorage $storage)
    {
    }

    public function consume(string $profile, string $key, int $limit, int $intervalSeconds): RateDecision
    {
        if (!preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $profile) || !preg_match('/\A[0-9a-f]{64}\z/', $key)
            || $limit < 1 || $intervalSeconds < 1 || $intervalSeconds > 86_400) {
            throw new \InvalidArgumentException('Invalid rate-limit profile or opaque key.');
        }

        return $this->boundedTransaction(function (Connection $db) use ($profile, $key, $limit, $intervalSeconds): RateDecision {
            // Keep the lock until commit; releasing inside the Symfony policy would expose stale state.
            $db->fetchOne('SELECT pg_advisory_xact_lock(1163285068, hashtext(?))', [$profile.'-'.$key]);

            return (new RateLimiterFactory([
                'id' => $profile,
                'policy' => 'fixed_window',
                'limit' => $limit,
                'interval' => $intervalSeconds.' seconds',
            ], $this->storage))->create($key)->consume();
        });
    }

    public function pruneExpired(int $limit): int
    {
        if ($limit < 1 || $limit > 10_000) {
            throw new \InvalidArgumentException('Invalid rate-limit cleanup batch size.');
        }

        return $this->boundedTransaction(fn (): int => $this->storage->pruneExpired($limit));
    }

    /**
     * @template T
     *
     * @param \Closure(Connection): T $work
     *
     * @return T
     */
    private function boundedTransaction(\Closure $work): mixed
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Rate limits require an independent transaction.');
        }

        return $this->connection->transactional(static function (Connection $db) use ($work): mixed {
            $db->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $db->executeStatement("SET LOCAL lock_timeout = '500ms'");
            $db->executeStatement("SET LOCAL statement_timeout = '2s'");

            return $work($db);
        });
    }
}
