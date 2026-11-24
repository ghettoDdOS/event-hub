<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ContentSnapshotFixture
{
    public const string EVENT = '00000000-0000-4000-8000-000000000003';
    public const string VENUE = '00000000-0000-4000-8000-000000000002';
    public const string CITY = '00000000-0000-4000-8000-000000000001';

    /** @return list<array<string, mixed>> */
    public static function items(): array
    {
        $name = ['ru' => 'Название', 'en' => 'Title'];

        return [
            ['kind' => 'city', 'id' => self::CITY, 'name' => $name],
            ['kind' => 'venue', 'id' => self::VENUE, 'name' => $name, 'address' => $name, 'cityId' => self::CITY, 'timeZone' => 'Europe/Moscow'],
            ['kind' => 'event', 'id' => self::EVENT, 'title' => $name, 'description' => $name, 'program' => $name,
                'cover' => null, 'venueId' => self::VENUE, 'speakerIds' => [], 'topicIds' => [],
                'startsAt' => '2030-01-01T12:00:00Z', 'registrationOpensAt' => '2020-01-01T12:00:00Z',
                'capacity' => 25, 'priceMinor' => 19900, 'currency' => 'RUB', 'status' => 'published',
                'organizerIds' => ['Opaque/Organizer-X']],
        ];
    }

    /** @param list<array<string, mixed>>|null $items
     * @param array<string, mixed> $overrides
     *
     * @return array{manifest: array<string, mixed>, pages: list<string>}
     */
    public static function snapshot(?array $items = null, array $overrides = []): array
    {
        $items ??= self::items();
        $pages = [];
        $metadata = [];
        foreach (array_chunk($items, 2) as $index => $chunk) {
            $pages[] = $bytes = json_encode(['items' => $chunk], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $metadata[] = ['index' => $index, 'itemCount' => count($chunk), 'sha256' => hash('sha256', $bytes)];
        }

        return ['manifest' => array_replace([
            'schemaVersion' => '1', 'snapshotId' => '00000000-0000-4000-8000-000000000099',
            'token' => str_repeat('private-snapshot-token', 2),
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z'), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 300),
            'pageSize' => 2, 'totalItems' => count($items),
            'checksum' => hash('sha256', implode('', array_map(static fn (array $p): string => $p['sha256']."\n", $metadata))),
            'pages' => $metadata,
        ], $overrides), 'pages' => $pages];
    }

    /** @param array{manifest: array<string, mixed>, pages: list<string>} $snapshot */
    public static function client(array $snapshot, ?\Closure $beforeRequest = null): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use ($snapshot, $beforeRequest): MockResponse {
            $beforeRequest?->__invoke($method);
            if (str_ends_with($url, '/snapshots') && 'POST' === $method) {
                return new MockResponse(json_encode($snapshot['manifest'], JSON_THROW_ON_ERROR), ['response_headers' => ['content-type: application/json']]);
            }
            $page = (int) basename($url);
            if ('GET' !== $method || !str_contains($url, '/pages/') || !isset($snapshot['pages'][$page])) {
                return new MockResponse('', ['http_code' => 410]);
            }

            return new MockResponse($snapshot['pages'][$page], ['response_headers' => ['content-type: application/json']]);
        }, 'https://cms.example.test');
    }
}
