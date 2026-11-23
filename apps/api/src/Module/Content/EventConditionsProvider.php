<?php

declare(strict_types=1);

namespace App\Module\Content;

use Doctrine\DBAL\Connection;

final readonly class EventConditionsProvider
{
    public function __construct(private Connection $connection)
    {
    }

    public function known(string $eventId): KnownConditions
    {
        if (!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $eventId)) {
            throw new UnknownEvent();
        }
        $row = $this->connection->fetchAssociative("SELECT generation, document->>'status' AS status,
            document->>'startsAt' AS starts_at, document->>'registrationOpensAt' AS opens_at,
            document->>'capacity' AS capacity, document->>'priceMinor' AS price_minor
            FROM content_document WHERE id = ? AND kind = 'event'", [$eventId]);
        if (false === $row) {
            throw new UnknownEvent();
        }
        foreach ($row as $value) {
            if (!is_string($value) && !is_int($value)) {
                throw new \UnexpectedValueException('Invalid stored conditions.');
            }
        }

        return new KnownConditions($eventId, (int) $row['generation'], (string) $row['status'],
            new \DateTimeImmutable((string) $row['starts_at']), new \DateTimeImmutable((string) $row['opens_at']),
            (int) $row['capacity'], (int) $row['price_minor']);
    }

    /**
     * The callback writes through the same injected DBAL connection and must not
     * commit, reconnect or perform external I/O. Its write and conditions share one commit.
     *
     * @template T
     *
     * @param callable(KnownConditions): T $operation
     *
     * @return T
     */
    public function withLocked(string $eventId, callable $operation): mixed
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Conditions require an independent transaction.');
        }
        if (!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $eventId)) {
            throw new UnknownEvent();
        }

        return $this->connection->transactional(function (Connection $db) use ($eventId, $operation): mixed {
            $db->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $db->executeStatement("SET LOCAL lock_timeout = '1s'");
            $db->executeStatement("SET LOCAL statement_timeout = '3s'");
            if (false === $db->fetchOne("SELECT id FROM content_document WHERE id=? AND kind='event' FOR UPDATE", [$eventId])) {
                throw new UnknownEvent();
            }

            return $operation($this->known($eventId));
        });
    }
}
