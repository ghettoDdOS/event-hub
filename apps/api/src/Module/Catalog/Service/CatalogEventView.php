<?php

declare(strict_types=1);

namespace App\Module\Catalog\Service;

use App\Module\Booking\Service\BookingAccess;
use App\Module\Catalog\Availability;
use App\Module\Content\ContentReadProvider;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\KnownConditions;
use App\Module\Identity\AccountPrincipal;
use Doctrine\DBAL\Connection;

/**
 * @phpstan-type Document array{id: string, kind: string, ...}
 * @phpstan-type CatalogResponse array{hidden: bool, body: array<string, mixed>}
 *
 * @phpstan-import-type CatalogFilters from ContentReadProvider
 */
final readonly class CatalogEventView
{
    public function __construct(
        private Connection $db,
        private ContentReadProvider $content,
        private EventConditionsProvider $conditions,
        private BookingAccess $booking,
    ) {
    }

    /**
     * @param CatalogFilters $filters
     *
     * @return array{items: list<array<string, mixed>>, generation: int, nextAfter: ?string}
     */
    public function page(array $filters, int $limit, ?string $after, ?int $generation): array
    {
        return $this->db->transactional(function () use ($filters, $limit, $after, $generation): array {
            $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");
            $page = $this->content->catalog($filters, $limit, $after, $generation);
            $ids = array_map(static fn (array $row): string => $row['event']['id'], $page['rows']);
            $counts = $this->booking->occupiedSeats($ids);
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $items = [];
            foreach ($page['rows'] as ['event' => $event, 'venue' => $venue, 'city' => $city, 'topics' => $topics]) {
                $conditions = new KnownConditions(
                    $event['id'], $page['generation'], 'published',
                    new \DateTimeImmutable(self::text($event['startsAt'] ?? null)),
                    new \DateTimeImmutable(self::text($event['registrationOpensAt'] ?? null)),
                    self::nonNegativeInt($event['capacity'] ?? null),
                    self::nonNegativeInt($event['priceMinor'] ?? null),
                );
                $availability = Availability::project($conditions, self::text($venue['timeZone'] ?? null), $now, $counts[$event['id']]);
                $items[] = self::card($event, $venue, $city, $topics, $conditions->priceMinor, $filters['locale'], $availability);
            }

            return ['items' => $items, 'generation' => $page['generation'], 'nextAfter' => $page['nextAfter']];
        });
    }

    /** @return CatalogResponse Null locale requests only the language-independent availability. */
    public function read(string $id, ?string $locale, ?AccountPrincipal $viewer): array
    {
        return $this->db->transactional(function () use ($id, $locale, $viewer): array {
            $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");
            $event = $this->conditions->known($id);
            $hidden = 'published' !== $event->status;
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            if ($hidden && !\in_array(true, $this->booking->eventAccess($id, $viewer, $now), true)) {
                return ['hidden' => true, 'body' => ['visibility' => 'withdrawn', 'eventId' => $id]];
            }
            $document = $this->content->event($id, $event->generation)->document;
            $venue = $this->related('venue', [self::text($document['venueId'] ?? null)], $event->generation)[0]
                ?? throw new \UnexpectedValueException('Missing accepted event venue.');
            $availability = Availability::project($event, self::text($venue['timeZone'] ?? null), $now, $this->booking->occupiedSeats([$id])[$id]);
            if (null === $locale) {
                return ['hidden' => $hidden, 'body' => $availability];
            }

            return ['hidden' => $hidden, 'body' => $this->detail($document, $venue, $event->generation, $event->priceMinor, $locale, $availability)];
        });
    }

    /**
     * @param Document             $event
     * @param Document             $venue
     * @param array<string, mixed> $availability
     *
     * @return array<string, mixed>
     */
    private function detail(array $event, array $venue, int $generation, int $price, string $locale, array $availability): array
    {
        $city = $this->related('city', [self::text($venue['cityId'] ?? null)], $generation)[0]
            ?? throw new \UnexpectedValueException('Missing accepted venue city.');
        $topics = $this->related('topic', self::ids($event['topicIds'] ?? null), $generation);
        $speakers = $this->related('speaker', self::ids($event['speakerIds'] ?? null), $generation);

        return [
            'visibility' => 'full',
            'card' => self::card($event, $venue, $city, $topics, $price, $locale, $availability),
            'description' => self::local($event['description'] ?? null, $locale),
            'program' => self::local($event['program'] ?? null, $locale),
            'venueAddress' => self::local($venue['address'] ?? null, $locale),
            'speakers' => array_map(static fn (array $speaker): array => [
                ...self::name($speaker, $locale),
                'position' => self::optionalLocal($speaker['position'] ?? null, $locale),
                'biography' => self::optionalLocal($speaker['biography'] ?? null, $locale),
                'photo' => self::image($speaker['photo'] ?? null, $locale),
            ], $speakers),
        ];
    }

    /**
     * @param Document             $event
     * @param Document             $venue
     * @param Document             $city
     * @param list<Document>       $topics
     * @param array<string, mixed> $availability
     *
     * @return array<string, mixed>
     */
    private static function card(array $event, array $venue, array $city, array $topics, int $price, string $locale, array $availability): array
    {
        return [
            'title' => self::local($event['title'] ?? null, $locale),
            'city' => self::name($city, $locale),
            'venue' => self::name($venue, $locale),
            'topics' => array_map(static fn (array $topic): array => self::name($topic, $locale), $topics),
            'cover' => self::image($event['cover'] ?? null, $locale),
            'priceMinor' => $price,
            'currency' => 'RUB',
            'availability' => $availability,
        ];
    }

    /** @param Document $document
     * @return array{id: string, name: string}
     */
    private static function name(array $document, string $locale): array
    {
        return ['id' => $document['id'], 'name' => self::local($document['name'] ?? null, $locale)];
    }

    /**
     * @param list<string> $ids
     *
     * @return list<Document>
     */
    private function related(string $kind, array $ids, int $generation): array
    {
        if ([] === $ids) {
            return [];
        }
        $found = array_column($this->content->batch($kind, $ids, $generation)->documents, null, 'id');

        return array_map(static fn (string $id): array => $found[$id] ?? throw new \UnexpectedValueException('Missing accepted relation.'), $ids);
    }

    /** @return list<string> */
    private static function ids(mixed $ids): array
    {
        if (!\is_array($ids) || !array_is_list($ids)) {
            throw new \UnexpectedValueException('Invalid accepted relations.');
        }

        return array_map(self::text(...), $ids);
    }

    /** @return array{url: string, alt: string}|null */
    private static function image(mixed $image, string $locale): ?array
    {
        if (null === $image) {
            return null;
        }
        if (!\is_array($image)) {
            throw new \UnexpectedValueException('Invalid accepted image.');
        }

        return ['url' => self::text($image['url'] ?? null), 'alt' => self::local($image['alt'] ?? null, $locale)];
    }

    private static function local(mixed $translations, string $locale): string
    {
        return self::text(\is_array($translations) ? $translations[$locale] ?? null : null);
    }

    private static function optionalLocal(mixed $translations, string $locale): ?string
    {
        return null === $translations ? null : self::local($translations, $locale);
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) && '' !== $value ? $value : throw new \UnexpectedValueException('Invalid accepted catalog field.');
    }

    private static function nonNegativeInt(mixed $value): int
    {
        return \is_int($value) && $value >= 0 ? $value : throw new \UnexpectedValueException('Invalid accepted catalog number.');
    }
}
