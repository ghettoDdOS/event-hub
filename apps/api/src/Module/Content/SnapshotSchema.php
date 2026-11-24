<?php

declare(strict_types=1);

namespace App\Module\Content;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-type Manifest array{snapshotId: string, token: string, createdAt: string, expiresAt: string, pageSize: int, totalItems: int, checksum: string, pages: list<array{index: int, itemCount: int, sha256: string}>}
 */
final readonly class SnapshotSchema
{
    public function __construct(#[Autowire('%env(CMS_MEDIA_ORIGIN)%')] private string $mediaOrigin)
    {
    }

    /** @return Manifest */
    public function manifest(string $bytes): array
    {
        $m = self::object(json_decode($bytes, true, 32, JSON_THROW_ON_ERROR));
        self::keys($m, ['schemaVersion', 'snapshotId', 'token', 'createdAt', 'expiresAt', 'pageSize', 'totalItems', 'checksum', 'pages']);
        self::require('1' === $m['schemaVersion']);
        $token = self::text($m['token'], 256);
        self::require((bool) preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $token));
        $created = self::instant($m['createdAt']);
        $expires = self::instant($m['expiresAt']);
        self::require(300 === $expires->getTimestamp() - $created->getTimestamp()
            && $created->getTimestamp() <= time() + 5 && $expires->getTimestamp() > time());
        $size = self::integer($m['pageSize'], 1, 100);
        $total = self::integer($m['totalItems'], 0, 409600);
        $pages = [];
        $hashes = '';
        $entries = self::list($m['pages']);
        self::require(count($entries) <= 4096 && count($entries) === (int) ceil($total / $size));
        foreach ($entries as $index => $entry) {
            $entry = self::object($entry);
            self::keys($entry, ['index', 'itemCount', 'sha256']);
            self::require($entry['index'] === $index && $entry['itemCount'] === min($size, $total - $index * $size));
            $hash = self::digest($entry['sha256']);
            $pages[] = ['index' => $index, 'itemCount' => (int) $entry['itemCount'], 'sha256' => $hash];
            $hashes .= $hash."\n";
        }
        $checksum = self::digest($m['checksum']);
        self::require(hash_equals($checksum, hash('sha256', $hashes)));

        return ['snapshotId' => self::uuid($m['snapshotId']), 'token' => $token,
            'createdAt' => self::text($m['createdAt'], 64), 'expiresAt' => self::text($m['expiresAt'], 64),
            'pageSize' => $size, 'totalItems' => $total, 'checksum' => $checksum, 'pages' => $pages];
    }

    /** @return list<array<string, mixed>> */
    public function page(string $bytes, int $count): array
    {
        $page = self::object(json_decode($bytes, true, 32, JSON_THROW_ON_ERROR));
        self::keys($page, ['items']);
        $items = self::list($page['items']);
        self::require(count($items) === $count);

        return array_map($this->document(...), $items);
    }

    /** @return array<string, mixed> */
    private function document(mixed $value): array
    {
        $d = self::object($value);
        $kind = self::text($d['kind'] ?? null, 8);
        self::uuid($d['id'] ?? null);
        $fields = match ($kind) {
            'city', 'topic' => ['name'],
            'venue' => ['name', 'address', 'cityId', 'timeZone'],
            'speaker' => ['name', 'biography', 'position', 'photo'],
            'event' => ['title', 'description', 'program', 'cover', 'venueId', 'speakerIds', 'topicIds', 'startsAt',
                'registrationOpensAt', 'capacity', 'priceMinor', 'currency', 'status', 'organizerIds'],
            default => throw new SyncFailure(),
        };
        self::keys($d, ['kind', 'id', ...$fields]);
        self::localized($d['event' === $kind ? 'title' : 'name']);
        if ('venue' === $kind) {
            self::localized($d['address']);
            self::uuid($d['cityId']);
            self::require(in_array(self::text($d['timeZone'], 64), \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true));
        } elseif ('speaker' === $kind) {
            if (null !== $d['biography']) {
                self::localized($d['biography'], true);
            }
            if (null !== $d['position']) {
                self::localized($d['position']);
            }
            $this->media($d['photo']);
        } elseif ('event' === $kind) {
            self::localized($d['description'], true);
            self::localized($d['program'], true);
            $this->media($d['cover']);
            self::uuid($d['venueId']);
            foreach (['speakerIds', 'topicIds', 'organizerIds'] as $field) {
                $ids = self::list($d[$field]);
                self::require(count($ids) <= 100);
                $strings = [];
                foreach ($ids as $id) {
                    if ('organizerIds' === $field) {
                        $strings[] = $id = self::text($id, 128);
                        self::require((bool) preg_match('/^\S+$/uD', $id));
                    } else {
                        $strings[] = self::uuid($id);
                    }
                }
                self::require(count(array_unique($strings, SORT_STRING)) === count($ids));
            }
            $price = self::integer($d['priceMinor'], 0, 9007199254740991);
            self::integer($d['capacity'], 1, 2147483647);
            self::require('RUB' === $d['currency'] && in_array($d['status'], ['published', 'hidden', 'archived'], true));
            self::require(self::instant($d['registrationOpensAt'])->getTimestamp()
                < self::instant($d['startsAt'])->getTimestamp() - ($price > 0 ? 900 : 0));
        }

        return $d;
    }

    private function media(mixed $value): void
    {
        if (null === $value) {
            return;
        }
        $m = self::object($value);
        self::keys($m, ['url', 'mediaType', 'sizeBytes', 'alt']);
        $url = self::text($m['url'], 2048);
        $parts = parse_url($url);
        self::require(is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['pass'])
            && false !== filter_var($url, FILTER_VALIDATE_URL) && str_starts_with($url, rtrim($this->mediaOrigin, '/').'/')
            && (bool) preg_match('/^https:\/\/[^\/?#@]+$/D', rtrim($this->mediaOrigin, '/')));
        self::require(in_array($m['mediaType'], ['image/jpeg', 'image/png', 'image/webp'], true));
        self::integer($m['sizeBytes'], 1, 5242880);
        self::localized($m['alt']);
    }

    private static function localized(mixed $value, bool $rich = false): void
    {
        $pair = self::object($value);
        self::keys($pair, ['ru', 'en']);
        foreach ($pair as $text) {
            $text = self::text($text, $rich ? 131072 : 512);
            self::require((bool) preg_match('/[^\s\p{Z}]/u', $rich ? html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $text));
            if ($rich) {
                self::richText($text);
            }
        }
    }

    private static function richText(string $text): void
    {
        self::require(!preg_match('/<\s*[!?]|<\s*\/?\s*(html|head|body|meta)\b/i', $text));
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            self::require($dom->loadHTML('<html><head><meta charset="utf-8"></head><body>'.$text.'</body></html>', LIBXML_NONET));
            foreach ($dom->getElementsByTagName('*') as $element) {
                if (in_array($element->tagName, ['html', 'head', 'meta', 'body'], true)) {
                    continue;
                }
                self::require(in_array($element->tagName, ['p', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'blockquote', 'a'], true));
                foreach ($element->attributes as $attribute) {
                    self::require('a' === $element->tagName && 'href' === $attribute->name);
                    $url = html_entity_decode($attribute->value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $parts = parse_url($url);
                    self::require(is_array($parts) && in_array($parts['scheme'] ?? '', ['https', 'mailto'], true)
                        && !isset($parts['user']) && !isset($parts['pass']) && !preg_match('/[\x00-\x20\x7f]/', $url));
                    self::require('mailto' === $parts['scheme']
                        ? false !== filter_var(substr($url, 7), FILTER_VALIDATE_EMAIL)
                        : false !== filter_var($url, FILTER_VALIDATE_URL));
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return array<string, mixed> */
    public static function object(mixed $value): array
    {
        self::require(is_array($value));
        $result = [];
        foreach ($value as $key => $item) {
            self::require(is_string($key));
            $result[$key] = $item;
        }

        return $result;
    }

    /** @param array<string, mixed> $object
     * @param list<string> $keys
     */
    private static function keys(array $object, array $keys): void
    {
        self::require(count($object) === count($keys) && [] === array_diff($keys, array_keys($object)));
    }

    /** @return list<mixed> */
    public static function list(mixed $value): array
    {
        self::require(is_array($value) && array_is_list($value));

        return $value;
    }

    public static function text(mixed $value, int $max = 512): string
    {
        self::require(is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) >= 1 && mb_strlen($value) <= $max);

        return $value;
    }

    public static function uuid(mixed $value): string
    {
        $value = self::text($value, 36);
        self::require((bool) preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $value));

        return $value;
    }

    private static function integer(mixed $value, int $min, int $max): int
    {
        self::require(is_int($value) && $value >= $min && $value <= $max);

        return $value;
    }

    private static function digest(mixed $value): string
    {
        $value = self::text($value, 64);
        self::require((bool) preg_match('/^[0-9a-f]{64}$/D', $value));

        return $value;
    }

    private static function instant(mixed $value): \DateTimeImmutable
    {
        $value = self::text($value, 64);
        self::require((bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D', $value));
        $instant = new \DateTimeImmutable($value);
        $errors = \DateTimeImmutable::getLastErrors();
        self::require(false === $errors || (0 === $errors['warning_count'] && 0 === $errors['error_count']));

        return $instant;
    }

    /** @phpstan-assert true $condition */
    public static function require(bool $condition): void
    {
        if (!$condition) {
            throw new SyncFailure();
        }
    }
}
