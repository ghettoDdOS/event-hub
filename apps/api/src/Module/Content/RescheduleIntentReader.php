<?php

declare(strict_types=1);

namespace App\Module\Content;

use Doctrine\DBAL\Connection;

final readonly class RescheduleIntentReader
{
    public const string SOURCE = 'cms-content';
    private const int MAX_INTENTS = 100;

    public function __construct(private Connection $connection)
    {
    }

    public function read(?RescheduleCursor $after = null, int $limit = self::MAX_INTENTS): ReschedulePage
    {
        if ($limit < 1 || $limit > self::MAX_INTENTS) {
            throw new \InvalidArgumentException('Invalid reschedule page limit.');
        }
        $select = 'SELECT generation, event_id, previous_start, new_start FROM content_outbox';
        $order = ' ORDER BY generation, event_id LIMIT ?';
        $rows = null === $after
            ? $this->connection->fetchAllAssociative($select.$order, [$limit])
            : $this->connection->fetchAllAssociative($select.' WHERE (generation, event_id) > (?, ?)'.$order, [$after->generation, $after->eventId, $limit]);

        $utc = new \DateTimeZone('UTC');
        $intents = [];
        $cursor = $after;
        foreach ($rows as $row) {
            if ((!is_int($row['generation']) && !is_string($row['generation'])) || !is_string($row['event_id'])
                || !is_string($row['previous_start']) || !is_string($row['new_start'])) {
                throw new \UnexpectedValueException('Invalid stored reschedule intent.');
            }
            $intents[] = new RescheduleIntent(self::SOURCE, (int) $row['generation'], $row['event_id'],
                (new \DateTimeImmutable($row['previous_start']))->setTimezone($utc),
                (new \DateTimeImmutable($row['new_start']))->setTimezone($utc));
        }
        if ([] !== $intents) {
            $last = $intents[array_key_last($intents)];
            $cursor = new RescheduleCursor($last->generation, $last->eventId);
        }

        return new ReschedulePage($intents, $cursor);
    }
}
