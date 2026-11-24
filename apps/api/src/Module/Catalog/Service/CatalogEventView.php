<?php

declare(strict_types=1);

namespace App\Module\Catalog\Service;

use App\Module\Booking\Service\BookingAccess;
use App\Module\Catalog\Availability;
use App\Module\Content\ContentReadProvider;
use App\Module\Content\EventConditionsProvider;
use App\Module\Identity\AccountPrincipal;
use Doctrine\DBAL\Connection;

/**
 * @phpstan-type Document array{id: string, kind: string, ...}
 * @phpstan-type CatalogResponse array{hidden: bool, body: array<string, mixed>}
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
        $name = static fn (array $document): array => ['id' => $document['id'], 'name' => self::local($document['name'] ?? null, $locale)];
        $topics = $this->related('topic', self::ids($event['topicIds'] ?? null), $generation);
        $speakers = $this->related('speaker', self::ids($event['speakerIds'] ?? null), $generation);

        return [
            'visibility' => 'full',
            'card' => [
                'title' => self::local($event['title'] ?? null, $locale),
                'city' => $name($city),
                'venue' => $name($venue),
                'topics' => array_map($name, $topics),
                'cover' => self::image($event['cover'] ?? null, $locale),
                'priceMinor' => $price,
                'currency' => 'RUB',
                'availability' => $availability,
            ],
            'description' => self::local($event['description'] ?? null, $locale),
            'program' => self::local($event['program'] ?? null, $locale),
            'venueAddress' => self::local($venue['address'] ?? null, $locale),
            'speakers' => array_map(static fn (array $speaker): array => [
                ...$name($speaker),
                'position' => self::optionalLocal($speaker['position'] ?? null, $locale),
                'biography' => self::optionalLocal($speaker['biography'] ?? null, $locale),
                'photo' => self::image($speaker['photo'] ?? null, $locale),
            ], $speakers),
        ];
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
}
