<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\EventManager;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\ContentProcess;
use EventHub\Content\ContentLock;
use EventHub\Content\Tests\Support\ServiceHttp;
use EventHub\Content\Tests\Support\ServiceWorkerGuard;
use EventHub\Content\Tests\Support\DirectoryHttp;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());
beforeEach(function (): void {
    $this->directoryFixture = new DirectoryHttp();
    $this->directoryFixture->state(['items' => [['id' => 'opaque-организатор', 'displayName' => 'Opaque organizer']]]);
});
afterEach(fn() => $this->directoryFixture->close());

it('authenticates real HTTP independently from browser cookies, rotates keys and returns immutable pages and current revocations', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $uuid = CIBlockElement::GetByID($f['event'])->Fetch()['XML_ID'];
        expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ['opaque-организатор']]);
        $key = bin2hex(random_bytes(32));
        $old = bin2hex(random_bytes(32));
        $directory = bin2hex(random_bytes(32));
        $server = new ServiceHttp(['CMS_CONTENT_READ_KEY' => $key, 'CMS_CONTENT_READ_PREVIOUS_KEY' => $old, 'CMS_ORGANIZER_DIRECTORY_KEY' => $directory]);
        try {
            foreach ([[], ['Cookie' => 'EVENTHUB_CMS_SID=' . bin2hex(random_bytes(16))], ['Authorization' => 'Bearer ' . $directory]] as $headers) {
                $response = $server->request("/internal/content/v1/events/$uuid/organizers", headers: $headers);
                expect($response['status'])->toBe(401)
                    ->and(json_decode($response['body'], true)['code'])->toBe('SERVICE_AUTH_REQUIRED')
                    ->and(count(array_filter($response['headers'], static fn(string $header): bool => stripos($header, 'Set-Cookie:') === 0)))->toBe(0);
            }
            foreach ([$old, $key] as $accepted) {
                $response = $server->request("/internal/content/v1/events/$uuid/organizers", headers: ['Authorization' => 'Bearer ' . $accepted]);
                expect($response['status'])->toBe(200)
                    ->and(json_decode($response['body'], true)['organizerIds'])->toBe(['opaque-организатор']);
            }
            $headers = ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'];
            expect($server->request('/internal/content/v1/snapshots', 'POST', '{"pageSize":101}', $headers)['status'])->toBe(400)
                ->and($server->request('/internal/content/v1/snapshots', 'POST', str_repeat(' ', 1025), $headers)['status'])->toBe(413)
                ->and($server->request('/internal/content/v2/snapshots', 'POST', '{}', $headers)['status'])->toBe(404);
            $response = $server->request('/internal/content/v1/snapshots', 'POST', '{"pageSize":2}', $headers);
            expect($response['status'])->toBe(200);
            $manifest = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
            $pageHeaders = ['Authorization' => 'Bearer ' . $key, 'X-Snapshot-Token' => $manifest['token']];
            $path = '/internal/content/v1/snapshots/' . $manifest['snapshotId'] . '/pages/0';
            $response = $server->request($path, headers: $pageHeaders);
            expect($response['status'])->toBe(200)
                ->and(hash('sha256', $response['body']))->toBe($manifest['pages'][0]['sha256']);
            $pageBytes = $response['body'];
            CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => false]);
            $response = $server->request("/internal/content/v1/events/$uuid/organizers", headers: $headers);
            expect($response['status'])->toBe(200)
                ->and(json_decode($response['body'], true)['organizerIds'])->toBe([]);
            expect($server->request($path, headers: $pageHeaders)['body'])->toBe($pageBytes);
            $server->close();
            $server = new ServiceHttp(['CMS_CONTENT_READ_KEY' => $key, 'CMS_CONTENT_READ_PREVIOUS_KEY' => '', 'CMS_ORGANIZER_DIRECTORY_KEY' => $directory]);
            expect($server->request("/internal/content/v1/events/$uuid/organizers", headers: ['Authorization' => 'Bearer ' . $old])['status'])->toBe(401)
                ->and($server->request("/internal/content/v1/events/$uuid/organizers", headers: ['Authorization' => 'Bearer ' . $key])['status'])->toBe(200);
        } finally {
            $server->close();
            Application::getConnection()->queryExecute('DELETE FROM b_eventhub_content_snapshot');
        }
    });
});

it('pages live organizer assignments without returning revoked events from an existing snapshot', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $organizer = 'opaque-организатор';
        $events = [];
        for ($i = 0; $i < 4; ++$i) {
            $fixture = ContentFixture::graph();
            $id = $fixture['event'];
            if ($i < 3) {
                expect((new CIBlockElement())->Update($id, ['ACTIVE' => 'Y']))->toBeTrue();
                expect((new CIBlockElement())->Update($id, ['ACTIVE' => 'N']))->toBeTrue();
                $events[CIBlockElement::GetByID($id)->Fetch()['XML_ID']] = $fixture;
            }
            CIBlockElement::SetPropertyValuesEx($id, $fixture['blocks']['events'], ['ORGANIZERS' => [$organizer]]);
        }
        ContentLock::finish();
        ksort($events, SORT_STRING);
        [$first, $revoked, $last] = array_keys($events);
        $key = bin2hex(random_bytes(32));
        $directory = bin2hex(random_bytes(32));
        $server = new ServiceHttp(['CMS_CONTENT_READ_KEY' => $key, 'CMS_ORGANIZER_DIRECTORY_KEY' => $directory]);
        $headers = ['Authorization' => 'Bearer ' . $key];
        $path = '/internal/content/v1/organizers/' . rawurlencode($organizer) . '/events';
        try {
            expect($server->request($path)['status'])->toBe(401)
                ->and($server->request($path, headers: ['Authorization' => 'Bearer ' . $directory])['status'])->toBe(401);
            expect($server->request($path . '?pageSize=1&pageSize=2', headers: $headers)['status'])->toBe(400);
            $snapshot = $server->request('/internal/content/v1/snapshots', 'POST', '{}', $headers + ['Content-Type' => 'application/json']);
            expect($snapshot['status'])->toBe(200);
            $page = $server->request($path . '?pageSize=1', headers: $headers);
            expect($page['status'])->toBe(200)
                ->and(json_decode($page['body'], true))->toBe(['eventIds' => [$first], 'nextCursor' => $first]);
            $next = $path . '?pageSize=1&afterEventId=' . $first;
            $page = $server->request($next, headers: $headers);
            expect($page['status'])->toBe(200)
                ->and(json_decode($page['body'], true))->toBe(['eventIds' => [$revoked], 'nextCursor' => $revoked]);
            CIBlockElement::SetPropertyValuesEx($events[$revoked]['event'], $events[$revoked]['blocks']['events'], ['ORGANIZERS' => false]);
            ContentLock::finish();
            $page = $server->request($next, headers: $headers);
            expect($page['status'])->toBe(200)
                ->and(json_decode($page['body'], true))->toBe(['eventIds' => [$last], 'nextCursor' => null]);
        } finally {
            $server->close();
            Application::getConnection()->queryExecute('DELETE FROM b_eventhub_content_snapshot');
        }
    });
});

it('abandons a snapshot blocked in native SQL without publishing partial delivery rows', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        ContentLock::finish();
        $key = bin2hex(random_bytes(32));
        $server = new ServiceHttp(['CMS_CONTENT_READ_KEY' => $key, 'CMS_CONTENT_READ_PREVIOUS_KEY' => '', 'CMS_ORGANIZER_DIRECTORY_KEY' => '']);
        $blocker = new ContentProcess();
        try {
            expect($blocker->command(['action' => 'snapshot-source-block', 'block' => $f['blocks']['events']])['ok'])->toBeTrue();
            $start = microtime(true);
            $response = $server->request('/internal/content/v1/snapshots', 'POST', '{}', ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json']);
            expect($response['status'])->toBe(503)
                ->and(json_decode($response['body'], true)['code'])->toBe('CONTENT_NOT_READY')
                ->and(microtime(true) - $start)->toBeLessThan(2.3);
            expect($blocker->command(['action' => 'unlock-tables'])['ok'])->toBeTrue();
            foreach (['snapshot', 'snapshot_delivery', 'snapshot_page'] as $table) {
                expect(Application::getConnection()->query("SELECT TOKEN_HASH FROM b_eventhub_content_$table LIMIT 1")->fetch())->toBeFalse();
            }
            expect($server->request('/internal/content/v1/snapshots', 'POST', '{}', ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'])['status'])->toBe(200);
        } finally {
            $blocker->close();
            $server->close();
            Application::getConnection()->queryExecute('DELETE FROM b_eventhub_content_snapshot');
        }
    });
});

it('enforces the wall clock budget even when the native core stalls before content dispatch', function (): void {
    $key = bin2hex(random_bytes(32));
    $server = new ServiceHttp(['CMS_CONTENT_READ_KEY' => $key, 'CMS_CONTENT_READ_PREVIOUS_KEY' => '', 'CMS_ORGANIZER_DIRECTORY_KEY' => '']);
    $manager = EventManager::getInstance();
    $path = '/../../../../app/tests/Support/ServiceWorkerGuard.php';
    $manager->registerEventHandlerCompatible('main', 'OnPageStart', 'main', ServiceWorkerGuard::class, 'delay', 100, $path);
    try {
        $start = microtime(true);
        $response = $server->request('/internal/content/v1/events/12345678-1234-4123-8123-123456789abc/organizers', headers: ['Authorization' => 'Bearer ' . $key]);
        expect($response['status'])->toBe(503)
            ->and(json_decode($response['body'], true)['code'])->toBe('CONTENT_NOT_READY')
            ->and(microtime(true) - $start)->toBeLessThan(2.3);
    } finally {
        $manager->unRegisterEventHandler('main', 'OnPageStart', 'main', ServiceWorkerGuard::class, 'delay', $path);
        $server->close();
    }
});

it('withholds direct native output and bounds a flooding worker without exposing its credentials', function (string $method, string $code): void {
    $key = bin2hex(random_bytes(32));
    $server = new ServiceHttp(['CMS_CONTENT_READ_KEY' => $key, 'CMS_CONTENT_READ_PREVIOUS_KEY' => '', 'CMS_ORGANIZER_DIRECTORY_KEY' => '']);
    $manager = EventManager::getInstance();
    $path = '/../../../../app/tests/Support/ServiceWorkerGuard.php';
    $manager->registerEventHandlerCompatible('main', 'OnPageStart', 'main', ServiceWorkerGuard::class, $method, 100, $path);
    try {
        $response = $server->request('/internal/content/v1/events/12345678-1234-4123-8123-123456789abc/organizers', headers: ['Authorization' => 'Bearer ' . $key]);
        expect($response['status'])->toBe(503)
            ->and(json_decode($response['body'], true)['code'])->toBe($code)
            ->and(str_contains($response['body'], $key) || str_contains($response['body'], 'SENSITIVE_SERVICE_OUTPUT'))->toBeFalse()
            ->and(strlen($response['body']))->toBeLessThan(1024);
    } finally {
        $manager->unRegisterEventHandler('main', 'OnPageStart', 'main', ServiceWorkerGuard::class, $method, $path);
        $server->close();
    }
})->with([
    ['noise', 'CONTENT_NOT_READY'],
    ['overflow', 'CONTENT_LIMIT_EXCEEDED'],
]);
