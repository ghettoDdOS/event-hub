<?php

declare(strict_types=1);

namespace App\Module\Content;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Internal read access. The returned documents are not authorized HTTP representations.
 *
 * @phpstan-type Document array{id: string, kind: string, ...}
 * @phpstan-type CatalogFilters array{locale: 'ru'|'en', onlyAvailable: bool, q?: string, cityId?: string, topicId?: string, fromDate?: string, toDate?: string}
 * @phpstan-type CatalogRow array{event: Document, venue: Document, city: Document, topics: list<Document>}
 */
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

        return $this->pageAfter($kind, $limit, $after, $expectedGeneration);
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

    public function workspaceEvents(int $limit, ?string $after): ContentReadResult
    {
        if ($limit < 1 || $limit > self::MAX_DOCUMENTS || (null !== $after && !self::isUuid($after))) {
            throw new \InvalidArgumentException('Invalid workspace continuation.');
        }

        return $this->pageAfter('event', $limit, $after, null);
    }

    private function pageAfter(string $kind, int $limit, ?string $after, ?int $expectedGeneration): ContentReadResult
    {
        $page = $this->read($kind, $expectedGeneration, null === $after ? 'TRUE' : 'd.id > ?', null === $after ? [] : [$after], $limit + 1);
        if (count($page->documents) <= $limit) {
            return $page;
        }

        return new ContentReadResult($page->generation, array_slice($page->documents, 0, $limit), $page->documents[$limit - 1]['id']);
    }

    /**
     * @param CatalogFilters $filters
     *
     * @return array{generation: int, rows: list<CatalogRow>, nextAfter: ?string}
     */
    public function catalog(array $filters, int $limit, ?string $after, ?int $expectedGeneration): array
    {
        if ($limit < 1 || $limit > self::MAX_DOCUMENTS || ($expectedGeneration ?? 0) < 0
            || (null !== $after && (null === $expectedGeneration || !self::isUuid($after)))) {
            throw new \InvalidArgumentException('Invalid catalog continuation.');
        }
        $params = ['generation' => $expectedGeneration, 'limit' => $limit + 1];
        $where = [];
        if (null !== $after) {
            $where[] = 'e.id > :after';
            $params['after'] = $after;
        }
        if (isset($filters['q'])) {
            $where[] = "(strpos(lower(e.document->'title'->>:titleLocale), lower(:titleQuery)) > 0
                OR strpos(lower(e.document->'description'->>:descriptionLocale), lower(:descriptionQuery)) > 0)";
            $params += ['titleLocale' => $filters['locale'], 'descriptionLocale' => $filters['locale'],
                'titleQuery' => $filters['q'], 'descriptionQuery' => $filters['q']];
        }
        if (isset($filters['cityId'])) {
            $where[] = "v.document->>'cityId' = :city";
            $params['city'] = $filters['cityId'];
        }
        if (isset($filters['topicId'])) {
            $where[] = "e.document->'topicIds' @> jsonb_build_array(CAST(:topic AS text))";
            $params['topic'] = $filters['topicId'];
        }
        $localDate = "((e.document->>'startsAt')::timestamptz AT TIME ZONE (v.document->>'timeZone'))::date";
        if (isset($filters['fromDate'])) {
            $where[] = $localDate.' >= CAST(:fromDate AS date)';
            $params['fromDate'] = $filters['fromDate'];
        }
        if (isset($filters['toDate'])) {
            $where[] = $localDate.' <= CAST(:toDate AS date)';
            $params['toDate'] = $filters['toDate'];
        }
        if ($filters['onlyAvailable']) {
            $where[] = "COALESCE((SELECT used FROM public.booking_active_occupancy WHERE event_id = e.id), 0)
                < CAST(e.document->>'capacity' AS bigint)";
        }
        $conditions = [] === $where ? '' : ' AND '.implode(' AND ', $where);

        // Project relations only for the bounded, already filtered page.
        $rows = $this->connection->fetchAllAssociative(<<<SQL
            SELECT s.generation, matched.event, matched.venue, city.document AS city, topics.documents AS topics
            FROM content_sync_state s
            LEFT JOIN LATERAL (
                SELECT e.id, e.document AS event, v.document AS venue
                FROM content_document e
                JOIN content_document v ON v.id = (e.document->>'venueId')::uuid
                    AND v.kind = 'venue' AND v.generation = s.generation
                WHERE e.kind = 'event' AND e.generation = s.generation AND e.document->>'status' = 'published'
                    AND s.generation = COALESCE(CAST(:generation AS bigint), s.generation)$conditions
                ORDER BY e.id LIMIT :limit
            ) matched ON TRUE
            LEFT JOIN content_document city ON city.id = (matched.venue->>'cityId')::uuid
                AND city.kind = 'city' AND city.generation = s.generation
            LEFT JOIN LATERAL (
                SELECT COALESCE(jsonb_agg(topic.document ORDER BY wanted.ordinality), '[]'::jsonb) AS documents
                FROM jsonb_array_elements_text(matched.event->'topicIds') WITH ORDINALITY wanted(id, ordinality)
                LEFT JOIN content_document topic ON topic.id = wanted.id::uuid
                    AND topic.kind = 'topic' AND topic.generation = s.generation
            ) topics ON TRUE
            WHERE s.id = 1 ORDER BY matched.id
            SQL, $params, ['limit' => ParameterType::INTEGER]);
        $generation = self::generation($rows, $expectedGeneration);
        $page = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            if (null === $row['event']) {
                continue;
            }
            $topicBytes = $row['topics'];
            if (!is_string($topicBytes)) {
                throw new \UnexpectedValueException('Invalid stored catalog topics.');
            }
            $page[] = [
                'event' => self::storedDocument($row['event'], 'event'),
                'venue' => self::storedDocument($row['venue'], 'venue'),
                'city' => self::storedDocument($row['city'], 'city'),
                'topics' => array_map(static fn (mixed $topic): array => self::document($topic, 'topic'),
                    SnapshotSchema::list(json_decode($topicBytes, true, 32, JSON_THROW_ON_ERROR))),
            ];
        }

        return ['generation' => $generation, 'rows' => $page,
            'nextAfter' => count($rows) > $limit ? $page[$limit - 1]['event']['id'] : null];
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
        $generation = self::generation($rows, $expectedGeneration);
        $documents = [];
        foreach ($rows as $row) {
            if (null === $row['document']) {
                continue;
            }
            $documents[] = self::storedDocument($row['document'], $kind);
        }

        return new ContentReadResult($generation, $documents);
    }

    /** @param list<array<string, mixed>> $rows */
    private static function generation(array $rows, ?int $expectedGeneration): int
    {
        $generation = $rows[0]['generation'] ?? null;
        if (!is_int($generation) && !is_string($generation)) {
            throw new \UnexpectedValueException('Missing accepted content generation.');
        }
        $generation = (int) $generation;
        if (null !== $expectedGeneration && $generation !== $expectedGeneration) {
            throw new GenerationChanged();
        }

        return $generation;
    }

    /** @return Document */
    private static function storedDocument(mixed $bytes, string $kind): array
    {
        if (!is_string($bytes)) {
            throw new \UnexpectedValueException('Invalid stored content document.');
        }

        return self::document(json_decode($bytes, true, 32, JSON_THROW_ON_ERROR), $kind);
    }

    /** @return Document */
    private static function document(mixed $value, string $kind): array
    {
        if (!is_array($value) || !is_string($value['id'] ?? null) || $kind !== ($value['kind'] ?? null)) {
            throw new \UnexpectedValueException('Invalid stored content identity.');
        }

        return $value;
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $value);
    }
}
