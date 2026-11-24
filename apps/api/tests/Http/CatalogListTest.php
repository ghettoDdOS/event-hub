<?php

declare(strict_types=1);

use App\Module\Booking\Service\BookingAccess;
use App\Module\Catalog\Service\CatalogEventView;
use App\Module\Content\ContentReadProvider;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Module\Identity\Service\AccountAccess;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;

/** @param array<string, int|string> $filters
 * @return array<string, mixed>
 */
function catalogListRequest(KernelBrowser $browser, array $filters, int $expected = 200): array
{
    $browser->request('GET', 'https://api.eventhub.example.test/api/events?'.http_build_query($filters));
    $response = $browser->getResponse();
    expect($response->getStatusCode())->toBe($expected);
    if (200 === $expected) {
        expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    }

    return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<array<string, mixed>> */
function catalogListItems(): array
{
    [$eastCity, $eastVenue, $event] = Fixture::items();
    $westCity = ['kind' => 'city', 'id' => '00000000-0000-4000-8000-000000000010', 'name' => ['en' => 'West City', 'ru' => 'Западный город']];
    $westVenue = array_replace($eastVenue, [
        'id' => '00000000-0000-4000-8000-000000000011',
        'name' => ['en' => 'West Hall', 'ru' => 'Западный зал'],
        'cityId' => $westCity['id'],
        'timeZone' => 'America/Los_Angeles',
    ]);
    $topic = ['kind' => 'topic', 'id' => '00000000-0000-4000-8000-000000000012', 'name' => ['en' => 'Technology', 'ru' => 'Технологии']];
    $event = array_replace($event, [
        'startsAt' => '2030-01-02T02:00:00Z',
        'title' => ['en' => 'A City Forum', 'ru' => 'Городской форум'],
        'description' => ['en' => 'An open technology discussion', 'ru' => 'Открытая дискуссия'],
        'topicIds' => [$topic['id']],
    ]);
    $westEvent = array_replace($event, ['venueId' => $westVenue['id']]);

    return [
        $eastCity, $westCity, $topic, $eastVenue, $westVenue,
        array_replace($event, ['id' => '00000000-0000-4000-8000-000000000020']),
        array_replace($westEvent, ['id' => '00000000-0000-4000-8000-000000000021', 'status' => 'hidden']),
        array_replace($westEvent, ['id' => '00000000-0000-4000-8000-000000000022', 'topicIds' => []]),
        array_replace($westEvent, ['id' => '00000000-0000-4000-8000-000000000023']),
        array_replace($westEvent, ['id' => '00000000-0000-4000-8000-000000000024', 'title' => ['en' => 'Second City Forum', 'ru' => 'Второй форум']]),
        array_replace($westEvent, ['id' => '00000000-0000-4000-8000-000000000025', 'startsAt' => '2030-01-02T08:00:00Z']),
    ];
}

/** @param list<array<string, mixed>> $items */
function publishCatalogListFixture(Connection $db, array $items): string
{
    $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'fixture-read-key');

    return (new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once();
}

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement('DELETE FROM content_outbox');
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL WHERE id=1');
});

it('filters the accepted and localized catalog before applying the page limit', function (): void {
    $browser = self::createClient();
    $browser->disableReboot();
    $db = self::getContainer()->get(Connection::class);
    $cms = new MockHttpClient([]);
    self::getContainer()->set('test.cms.client', $cms);
    expect(publishCatalogListFixture($db, catalogListItems()))->toBe('applied');
    $filters = [
        'locale' => 'en',
        'q' => 'OPEN TECHNOLOGY',
        'cityId' => '00000000-0000-4000-8000-000000000010',
        'topicId' => '00000000-0000-4000-8000-000000000012',
        'fromDate' => '2030-01-01',
        'toDate' => '2030-01-01',
        'pageSize' => 1,
    ];

    $first = catalogListRequest($browser, $filters);
    expect($first['items'])->toHaveCount(1)
        ->and($first['items'][0])->toMatchArray([
            'title' => 'A City Forum',
            'city' => ['id' => '00000000-0000-4000-8000-000000000010', 'name' => 'West City'],
            'venue' => ['id' => '00000000-0000-4000-8000-000000000011', 'name' => 'West Hall'],
            'topics' => [['id' => '00000000-0000-4000-8000-000000000012', 'name' => 'Technology']],
        ])
        ->and($first['items'][0]['availability'])->toMatchArray([
            'eventId' => '00000000-0000-4000-8000-000000000023',
            'timeZone' => 'America/Los_Angeles',
        ])
        ->and($first['nextCursor'])->toBeString();

    $next = catalogListRequest($browser, $filters + ['cursor' => $first['nextCursor']]);
    expect(array_column($next['items'], 'title'))->toBe(['Second City Forum'])
        ->and($next['nextCursor'])->toBeNull()
        ->and(catalogListRequest($browser, array_replace($filters, ['locale' => 'ru']))['items'])->toBe([])
        ->and($cms->getRequestsCount())->toBe(0);
});

it('rejects a missing required translation at snapshot import instead of publishing fallback text', function (): void {
    $browser = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $items = catalogListItems();
    unset($items[8]['title']['ru']);
    expect(publishCatalogListFixture($db, $items))->toBe('invalid_snapshot');

    expect(catalogListRequest($browser, ['locale' => 'ru']))->toBe(['items' => [], 'nextCursor' => null]);
});

it('rejects changed cursor scope and requires one clean restart after applying a new generation', function (): void {
    $browser = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $items = catalogListItems();
    expect(publishCatalogListFixture($db, $items))->toBe('applied');
    $filters = ['locale' => 'en', 'pageSize' => 1, 'q' => 'city forum'];
    $page = catalogListRequest($browser, $filters);
    expect($page['items'][0]['title'])->toBe('A City Forum')->and($page['nextCursor'])->toBeString();
    $next = $filters + ['cursor' => $page['nextCursor']];
    foreach ([['locale' => 'ru'], ['q' => 'another'], ['topicId' => '00000000-0000-4000-8000-000000000012'],
        ['onlyAvailable' => 'true'], ['pageSize' => 2], ['cursor' => $page['nextCursor'].'a']] as $changed) {
        expect(catalogListRequest($browser, array_replace($next, $changed), 400)['code'])->toBe('INVALID_CURSOR');
    }
    $browser->request('GET', 'https://api.eventhub.example.test/api/events?locale=en&%6cocale=ru');
    expect($browser->getResponse()->getStatusCode())->toBe(400);
    $browser->request('GET', 'https://api.eventhub.example.test/api/events?locale=en&surprise[]=x');
    expect($browser->getResponse()->getStatusCode())->toBe(400);
    expect(catalogListRequest($browser, ['locale' => 'en', 'fromDate' => '2030-02-29'], 400)['code'])->toBe('INVALID_CATALOG_FILTER');

    $items[0]['name']['en'] = 'Eastern City Two';
    $items[2]['name']['en'] = 'Technology Two';
    $items[3]['name']['en'] = 'Eastern Hall Two';
    $items[5]['title']['en'] = 'City Forum Two';
    expect(publishCatalogListFixture($db, $items))->toBe('applied');

    $conflict = catalogListRequest($browser, $next, 409);
    expect($conflict['code'])->toBe('CATALOG_GENERATION_CHANGED')->and($conflict)->not->toHaveKey('items');
    $restarted = catalogListRequest($browser, $filters);
    expect($restarted['items'][0])->toMatchArray([
        'title' => 'City Forum Two',
        'city' => ['id' => Fixture::CITY, 'name' => 'Eastern City Two'],
        'venue' => ['id' => Fixture::VENUE, 'name' => 'Eastern Hall Two'],
        'topics' => [['id' => '00000000-0000-4000-8000-000000000012', 'name' => 'Technology Two']],
    ])->and($restarted['nextCursor'])->not->toBe($page['nextCursor']);
    expect(catalogListRequest($browser, $filters + ['cursor' => $restarted['nextCursor']])['items'])->toHaveCount(1);
});

it('fetches related documents and live occupancy without per-event database queries', function (): void {
    self::createClient();
    $container = self::getContainer();
    $db = $container->get(Connection::class);
    $items = catalogListItems();
    for ($i = 100; $i < 250; ++$i) {
        $items[] = array_replace($items[8], ['id' => sprintf('00000000-0000-4000-8000-%012d', $i)]);
    }
    expect(publishCatalogListFixture($db, $items))->toBe('applied');
    $logger = new class extends AbstractLogger {
        /** @var list<array<string, mixed>> */
        public array $selects = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            if (str_starts_with($context['sql'] ?? '', 'SELECT')) {
                $this->selects[] = $context;
            }
        }
    };
    $config = (new Configuration())->setMiddlewares([new Middleware($logger)]);
    $observed = DriverManager::getConnection($db->getParams(), $config);
    try {
        $catalog = new CatalogEventView($observed, new ContentReadProvider($observed), new EventConditionsProvider($observed),
            new BookingAccess($observed, $container->get(AccountAccess::class)));
        $filters = ['locale' => 'en', 'q' => 'city forum', 'onlyAvailable' => true, 'toDate' => '2030-01-01',
            'topicId' => '00000000-0000-4000-8000-000000000012'];
        $first = $catalog->page($filters, 1, null, null);
        expect($first['items'])->toHaveCount(1)->and($logger->selects)->toHaveCount(2);
        $logger->selects = [];
        $larger = $catalog->page($filters, 100, null, null);
        expect($larger['items'])->toHaveCount(100)
            ->and($larger['items'][0]['city'])->toBe($first['items'][0]['city'])
            ->and($larger['items'][99]['topics'])->toBe($first['items'][0]['topics'])
            ->and($logger->selects)->toHaveCount(2);
        [$selection, $occupancy] = $logger->selects;
        $plan = static function (array $query) use ($db): string {
            $json = $db->fetchOne('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$query['sql'],
                array_values($query['params']), array_values($query['types']));
            expect($json)->toBeString();

            return $json;
        };
        $selectionPlan = $plan($selection);
        expect($selectionPlan)->toContain('"Node Type": "Limit"', 'booking_registration', 'content_document');
        expect($plan($occupancy))->toContain('booking_registration', '"Node Type": "Aggregate"');
    } finally {
        $observed->close();
    }
});
