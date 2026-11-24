<?php

declare(strict_types=1);

namespace App\Module\Content;

use Doctrine\DBAL\Connection;

/** Internal read access. The returned documents are not authorized HTTP representations. */
final readonly class ContentReadProvider
{
    private const int MAX_DOCUMENTS = 100;
    private const array KINDS = ['city', 'topic', 'venue', 'speaker', 'event'];

    public function __construct(private Connection $connection)
    {
    }

    public function page(string $kind, int $limit = self::MAX_DOCUMENTS, ?string $after = null, ?int $expectedGeneration = null): ContentReadResult
    {
        if ($limit < 1 || $limit > self::MAX_DOCUMENTS) {
            throw new \InvalidArgumentException('Invalid content page limit.');
        }
        if (null !== $after && (null === $expectedGeneration || !self::isUuid($after))) {
            throw new \InvalidArgumentException('Continuation requires a valid UUID and generation.');
        }
        $page = $this->read($kind, $expectedGeneration, null === $after ? 'TRUE' : 'd.id > ?', null === $after ? [] : [$after], $limit + 1);
        if (count($page->documents) <= $limit) {
            return $page;
        }

        return new ContentReadResult($page->generation, array_slice($page->documents, 0, $limit), $page->documents[$limit - 1]['id']);
    }

    public function event(string $eventId, ?int $expectedGeneration = null): ContentEvent
    {
        if (!self::isUuid($eventId)) {
            throw new UnknownEvent();
        }
        $result = $this->read('event', $expectedGeneration, 'd.id = ?', [$eventId], 1);
        $document = $result->documents[0] ?? throw new UnknownEvent();

        return new ContentEvent($result->generation, $document);
    }

    /**
     * Returns found documents of the requested kind once each, in UUID order.
     *
     * @param array<array-key, string> $ids UUIDs as a list, not a map
     */
    public function batch(string $kind, array $ids, ?int $expectedGeneration = null): ContentReadResult
    {
        if (!array_is_list($ids) || count($ids) > self::MAX_DOCUMENTS) {
            throw new \InvalidArgumentException('Invalid content batch size.');
        }
        foreach ($ids as $id) {
            if (!self::isUuid($id)) {
                throw new \InvalidArgumentException('Invalid content batch UUID.');
            }
        }
        $predicate = [] === $ids ? 'FALSE' : 'd.id IN ('.implode(',', array_fill(0, count($ids), '?')).')';

        return $this->read($kind, $expectedGeneration, $predicate, $ids, self::MAX_DOCUMENTS);
    }

    /** @param list<string> $ids */
    private function read(string $kind, ?int $expectedGeneration, string $predicate, array $ids, int $limit): ContentReadResult
    {
        if (!in_array($kind, self::KINDS, true) || ($expectedGeneration ?? 0) < 0) {
            throw new \InvalidArgumentException('Invalid content kind or generation.');
        }
        // One statement sees the same committed snapshot for the generation and documents, including empty pages.
        $rows = $this->connection->fetchAllAssociative('SELECT s.generation, matched.document
            FROM content_sync_state s
            LEFT JOIN LATERAL (
                SELECT d.id, d.document FROM content_document d
                WHERE d.generation = s.generation AND s.generation = COALESCE(CAST(? AS bigint), s.generation)
                    AND d.kind = ? AND '.$predicate.'
                ORDER BY d.id LIMIT ?
            ) matched ON TRUE WHERE s.id = 1 ORDER BY matched.id', [$expectedGeneration, $kind, ...$ids, $limit]);
        $generation = $rows[0]['generation'] ?? null;
        if (!is_int($generation) && !is_string($generation)) {
            throw new \UnexpectedValueException('Missing accepted content generation.');
        }
        $generation = (int) $generation;
        if (null !== $expectedGeneration && $generation !== $expectedGeneration) {
            throw new GenerationChanged();
        }

        $documents = [];
        foreach ($rows as $row) {
            if (null === $row['document']) {
                continue;
            }
            if (!is_string($row['document'])) {
                throw new \UnexpectedValueException('Invalid stored content document.');
            }
            $document = SnapshotSchema::object(json_decode($row['document'], true, 32, JSON_THROW_ON_ERROR));
            if (!is_string($document['id'] ?? null) || $kind !== ($document['kind'] ?? null)) {
                throw new \UnexpectedValueException('Invalid stored content identity.');
            }
            $documents[] = $document;
        }

        return new ContentReadResult($generation, $documents);
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $value);
    }
}
