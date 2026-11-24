<?php

declare(strict_types=1);

use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SyncFailure;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

it('loads verified immutable bytes and resolves the complete reference graph', function (): void {
    $source = Fixture::snapshot();
    $consumer = new SnapshotConsumer(Fixture::client($source), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    $snapshot = $consumer->load();
    expect($snapshot->checksum)->toBe($source['manifest']['checksum'])
        ->and(iterator_to_array($snapshot->documents()))->toBe(Fixture::items());
});

it('preserves distinct numeric-looking opaque organizer IDs and rejects exact duplicates', function (): void {
    $items = Fixture::items();
    $items[2]['organizerIds'] = ['1', '01'];
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    expect(iterator_to_array($consumer->load()->documents())[2]['organizerIds'])->toBe(['1', '01']);
    $items[2]['organizerIds'] = ['1', '1'];
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    expect(fn () => $consumer->load())->toThrow(SyncFailure::class);
});

it('rejects corrupt or incompatible complete snapshots', function (string $fault): void {
    $source = Fixture::snapshot();
    if ('bytes' === $fault) {
        $source['pages'][1] .= ' ';
    } elseif ('version' === $fault) {
        $source['manifest']['schemaVersion'] = '2';
    } elseif ('missing_page' === $fault) {
        array_pop($source['pages']);
    } elseif ('manifest_digest' === $fault) {
        $source['manifest']['checksum'] = str_repeat('0', 64);
    } elseif ('expired' === $fault) {
        $source['manifest']['createdAt'] = '2020-01-01T00:00:00Z';
        $source['manifest']['expiresAt'] = '2020-01-01T00:05:00Z';
    } elseif ('repeated_index' === $fault) {
        $source['manifest']['pages'][1]['index'] = 0;
    } else {
        $items = Fixture::items();
        match ($fault) {
            'reference' => $items[2]['venueId'] = Fixture::CITY,
            'translation' => $items[2]['program']['en'] = '',
            'price' => $items[2]['priceMinor'] = 1.5,
            'time' => $items[2]['registrationOpensAt'] = $items[2]['startsAt'],
            'timezone' => $items[1]['timeZone'] = 'Mars/Olympus',
            'unknown_field' => $items[2]['extra'] = 'value',
            'html' => $items[2]['description']['en'] = '<p onclick="alert(1)">Bad</p>',
            'duplicate' => $items[2]['id'] = Fixture::CITY,
            'order' => $items = array_reverse($items),
        };
        $source = Fixture::snapshot($items);
    }
    $consumer = new SnapshotConsumer(Fixture::client($source), new SnapshotSchema('https://cms.example.test'), 'service-read-key');
    expect(fn () => $consumer->load())->toThrow(SyncFailure::class);
})->with(['bytes', 'version', 'missing_page', 'manifest_digest', 'expired', 'repeated_index', 'reference',
    'translation', 'price', 'time', 'timezone', 'unknown_field', 'html', 'duplicate', 'order']);

it('enforces response and aggregate byte budgets while streaming', function (): void {
    $source = Fixture::snapshot();
    $consumer = new SnapshotConsumer(Fixture::client($source), new SnapshotSchema('https://cms.example.test'), 'service-read-key', 5.0, 128);
    expect(fn () => $consumer->load())->toThrow(SyncFailure::class, 'budget_exceeded');
});

it('enforces one deadline across pages rather than a fresh timeout per request', function (): void {
    $source = Fixture::snapshot();
    $client = new MockHttpClient(static function (string $method, string $url) use ($source): MockResponse {
        usleep(40000);
        $bytes = 'POST' === $method ? json_encode($source['manifest'], JSON_THROW_ON_ERROR) : $source['pages'][(int) basename($url)];

        return new MockResponse($bytes, ['response_headers' => ['content-type: application/json']]);
    }, 'https://cms.example.test');
    $consumer = new SnapshotConsumer($client, new SnapshotSchema('https://cms.example.test'), 'service-read-key', 0.1);
    expect(fn () => $consumer->load())->toThrow(SyncFailure::class, 'budget_exceeded');
});
