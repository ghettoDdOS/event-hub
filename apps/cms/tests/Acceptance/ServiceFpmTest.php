<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\ServiceHttp;
use EventHub\Content\Tests\Support\DirectoryHttp;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());
beforeEach(function (): void {
    $this->serviceKeys = [
        'current' => (string) getenv('CMS_CONTENT_READ_KEY'),
        'previous' => (string) getenv('CMS_CONTENT_READ_PREVIOUS_KEY'),
        'directory' => (string) getenv('CMS_ORGANIZER_DIRECTORY_KEY'),
    ];
    $this->directoryFixture = new DirectoryHttp();
    $this->directoryFixture->state(['items' => [['id' => 'Native-организатор', 'displayName' => 'Native organizer']]]);
});
afterEach(fn() => $this->directoryFixture->close());

it('serves authenticated snapshots and current revocations through the real nginx FPM route with independently configured keys', function (): void {
    $key = $this->serviceKeys['current'];
    $previous = $this->serviceKeys['previous'];
    $directory = $this->serviceKeys['directory'];
    if (strlen($key) < 32 || strlen($directory) < 32 || $key === $directory) {
        throw new RuntimeException('Native service acceptance requires distinct private runtime keys; no credentials are printed');
    }
    ContentMigrationFixture::run(function (VersionManager $manager) use ($key, $previous, $directory): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $uuid = CIBlockElement::GetByID($f['event'])->Fetch()['XML_ID'];
        expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ['Native-организатор']]);
        $client = new ServiceHttp([], native: true);
        try {
            $path = "/internal/content/v1/events/$uuid/organizers";
            foreach ([[], ['Cookie' => 'EVENTHUB_CMS_SID=' . bin2hex(random_bytes(16))], ['Authorization' => 'Bearer ' . $directory]] as $headers) {
                $response = $client->request($path, headers: $headers);
                expect($response['status'])->toBe(401)
                    ->and(json_decode($response['body'], true)['code'])->toBe('SERVICE_AUTH_REQUIRED')
                    ->and(count(array_filter($response['headers'], static fn(string $header): bool => strcasecmp($header, 'WWW-Authenticate: Bearer') === 0)))->toBe(1);
            }
            foreach (array_filter([$key, $previous]) as $accepted) {
                $requestId = bin2hex(random_bytes(16));
                $response = $client->request($path, headers: ['Authorization' => 'Bearer ' . $accepted, 'X-Request-ID' => $requestId]);
                expect($response['status'])->toBe(200)
                    ->and(count(array_filter($response['headers'], static fn(string $header): bool => strcasecmp($header, 'X-Request-ID: ' . $requestId) === 0)))->toBe(1)
                    ->and(json_decode($response['body'], true)['organizerIds'])->toBe(['Native-организатор']);
            }
            $retired = (string) getenv('CMS_TEST_RETIRED_KEY');
            if ($retired !== '') {
                expect($client->request($path, headers: ['Authorization' => 'Bearer ' . $retired])['status'])->toBe(401);
            }
            $headers = ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'];
            expect($client->request('/internal/content/v1/snapshots', 'POST', '{"pageSize":101}', $headers)['status'])->toBe(400);
            $response = $client->request('/internal/content/v1/snapshots', 'POST', '{"pageSize":2}', $headers);
            expect($response['status'])->toBe(200);
            $manifest = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
            expect($manifest['totalItems'])->toBe(5);
            foreach ($manifest['pages'] as $page) {
                $response = $client->request('/internal/content/v1/snapshots/' . $manifest['snapshotId'] . '/pages/' . $page['index'], headers: ['Authorization' => 'Bearer ' . $key, 'X-Snapshot-Token' => $manifest['token']]);
                expect($response['status'])->toBe(200)
                    ->and(hash('sha256', $response['body']))->toBe($page['sha256']);
            }
            CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => false]);
            $response = $client->request($path, headers: $headers);
            expect($response['status'])->toBe(200)
                ->and(json_decode($response['body'], true)['organizerIds'])->toBe([]);
        } finally {
            $client->close();
            Application::getConnection()->queryExecute('DELETE FROM b_eventhub_content_snapshot');
        }
    });
});
