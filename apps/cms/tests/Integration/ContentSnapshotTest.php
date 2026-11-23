<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use EventHub\Content\ContentLock;
use EventHub\Content\ContentSnapshot;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\ContentProcess;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('materializes only exported events and their dependencies with deterministic pages that survive concurrent edits', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $draft = (int) (new CIBlockElement())->Add(['IBLOCK_ID' => $f['blocks']['events'], 'NAME' => 'Incomplete draft', 'ACTIVE' => 'N']);
        expect($draft)->toBeGreaterThan(0)
            ->and((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        $uuid = CIBlockElement::GetByID($f['event'])->Fetch()['XML_ID'];
        ContentLock::finish();
        $manifest = ContentSnapshot::create(2);
        try {
            expect($manifest['schemaVersion'])->toBe('1')
                ->and($manifest['totalItems'])->toBe(5)
                ->and($manifest['pageSize'])->toBe(2)
                ->and($manifest['pages'])->toHaveCount(3)
                ->and(strtotime($manifest['expiresAt']) - strtotime($manifest['createdAt']))->toBe(300);
            $pages = [];
            $items = [];
            $digests = '';
            foreach ($manifest['pages'] as $index => $page) {
                $bytes = ContentSnapshot::page($manifest['snapshotId'], $manifest['token'], $index);
                $pages[] = $bytes;
                expect(hash('sha256', $bytes))->toBe($page['sha256'])
                    ->and($page['index'])->toBe($index);
                $decoded = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
                expect(count($decoded['items']))->toBe($page['itemCount']);
                array_push($items, ...$decoded['items']);
                $digests .= $page['sha256'] . "\n";
            }
            expect($manifest['checksum'])->toBe(hash('sha256', $digests))
                ->and(array_column($items, 'kind'))->toBe(['city', 'topic', 'venue', 'speaker', 'event'])
                ->and($items[4]['id'])->toBe($uuid)
                ->and($items[4]['priceMinor'])->toBe(100)
                ->and($items[4]['description'])->toBe(['ru' => '<p>Description RU</p>', 'en' => '<p>Description EN</p>'])
                ->and($items[4]['venueId'])->toBe($items[2]['id'])
                ->and($items[2]['cityId'])->toBe($items[0]['id']);
            $editor = new ContentProcess();
            try {
                expect($editor->command(['action' => 'update', 'id' => $f['city'], 'fields' => ['NAME' => 'Concurrent city']])['result'])->toBeTrue()
                    ->and($editor->command(['action' => 'finish'])['ok'])->toBeTrue();
            } finally {
                $editor->close();
            }
            foreach ($pages as $index => $bytes) {
                expect(ContentSnapshot::page($manifest['snapshotId'], $manifest['token'], $index))->toBe($bytes);
            }
            $next = ContentSnapshot::create(2);
            expect($next['checksum'])->not->toBe($manifest['checksum'])
                ->and(json_decode(ContentSnapshot::page($next['snapshotId'], $next['token'], 0), true)['items'][0]['name']['ru'])->toBe('Concurrent city');
        } finally {
            Application::getConnection()->queryExecute('DELETE FROM b_eventhub_content_snapshot');
        }
    });
});

it('rejects unknown, mismatched, expired and out of range handles without exposing token validity and handles an empty catalog', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        ContentLock::finish();
        $manifest = ContentSnapshot::create(50);
        $db = Application::getConnection();
        try {
            expect($manifest['totalItems'])->toBe(0)->and($manifest['pages'])->toBe([])
                ->and($manifest['checksum'])->toBe(hash('sha256', ''));
            foreach ([
                [$manifest['snapshotId'], $manifest['token'], 0],
                [$manifest['snapshotId'], bin2hex(random_bytes(32)), 0],
                ['12345678-1234-4123-8123-123456789abc', $manifest['token'], 0],
            ] as $arguments) {
                expect(fn() => ContentSnapshot::page(...$arguments))->toThrow(DomainException::class);
            }
            $db->queryExecute('UPDATE b_eventhub_content_snapshot SET EXPIRES_AT=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)');
            expect(fn() => ContentSnapshot::page($manifest['snapshotId'], $manifest['token'], 0))->toThrow(DomainException::class)
                ->and(fn() => ContentSnapshot::create(101))->toThrow(DomainException::class);
        } finally {
            $db->queryExecute('DELETE FROM b_eventhub_content_snapshot');
        }
    });
});

it('refuses assembly while a native writer is in flight instead of reading an intermediate graph', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        ContentLock::finish();
        $editor = new ContentProcess();
        try {
            expect($editor->command(['action' => 'acquire'])['ok'])->toBeTrue();
            $started = microtime(true);
            expect(fn() => ContentSnapshot::create(50))->toThrow(DomainException::class)
                ->and(microtime(true) - $started)->toBeLessThan(2)
                ->and(Application::getConnection()->query('SELECT TOKEN_HASH FROM b_eventhub_content_snapshot LIMIT 1')->fetch())->toBeFalse();
            expect($editor->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and((int) $editor->command(['action' => 'snapshot-builder-lock'])['result'])->toBe(1);
            $started = microtime(true);
            expect(fn() => ContentSnapshot::create(50))->toThrow(DomainException::class)
                ->and(microtime(true) - $started)->toBeLessThan(2);
        } finally {
            $editor->close();
        }
    });
});

it('never issues a handle for a broken graph or an oversized page and preserves an earlier immutable delivery', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        ContentLock::finish();
        $old = ContentSnapshot::create(100);
        $bytes = ContentSnapshot::page($old['snapshotId'], $old['token'], 0);
        $db = Application::getConnection();
        try {
            $property = ContentMigrationFixture::properties($f['blocks']['cities'])['NAME_EN']['ID'];
            $db->queryExecute("UPDATE b_iblock_element_prop_s{$f['blocks']['cities']} SET PROPERTY_$property='' WHERE IBLOCK_ELEMENT_ID={$f['city']}");
            $db->queryExecute('UPDATE b_eventhub_content_snapshot_delivery SET CACHE_UNTIL=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)');
            expect(fn() => ContentSnapshot::create(100))->toThrow(DomainException::class)
                ->and((int) $db->query('SELECT COUNT(*) AS TOTAL FROM b_eventhub_content_snapshot')->fetch()['TOTAL'])->toBe(1)
                ->and(ContentSnapshot::page($old['snapshotId'], $old['token'], 0))->toBe($bytes);
            $db->queryExecute("UPDATE b_iblock_element_prop_s{$f['blocks']['cities']} SET PROPERTY_$property='Same name' WHERE IBLOCK_ELEMENT_ID={$f['city']}");
            $values = $f['values'];
            foreach (['DESCRIPTION_RU', 'DESCRIPTION_EN', 'PROGRAM_RU', 'PROGRAM_EN'] as $field) {
                $values[$field] = ContentFixture::html('<p>' . str_repeat('A', 63000) . '</p>');
            }
            for ($i = 0; $i < 17; ++$i) {
                expect((int) (new CIBlockElement())->Add(['IBLOCK_ID' => $f['blocks']['events'], 'NAME' => 'Large page event', 'ACTIVE' => 'Y', 'PROPERTY_VALUES' => $values]))->toBeGreaterThan(0);
            }
            ContentLock::finish();
            try {
                ContentSnapshot::create(100);
                test()->fail('Oversized snapshot page was issued');
            } catch (\EventHub\Content\ServiceProblem $error) {
                expect($error->problemCode)->toBe('CONTENT_LIMIT_EXCEEDED');
            }
            expect((int) $db->query('SELECT COUNT(*) AS TOTAL FROM b_eventhub_content_snapshot')->fetch()['TOTAL'])->toBe(1)
                ->and(ContentSnapshot::page($old['snapshotId'], $old['token'], 0))->toBe($bytes);
        } finally {
            $db->queryExecute('DELETE FROM b_eventhub_content_snapshot');
        }
    });
});

it('exports verified raster media only from the configured HTTPS origin and refuses inconsistent stored file metadata', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $path = tempnam('/tmp', 'eh-snapshot-image-');
        $image = imagecreatetruecolor(2, 2);
        imagepng($image, $path);
        $origin = getenv('CMS_MEDIA_ORIGIN');
        $db = Application::getConnection();
        try {
            expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y',
                'DETAIL_PICTURE' => ['name' => 'cover.png', 'tmp_name' => $path, 'type' => 'image/png', 'size' => filesize($path), 'error' => UPLOAD_ERR_OK],
                'PROPERTY_VALUES' => $f['values'] + ['COVER_ALT_RU' => 'Обложка', 'COVER_ALT_EN' => 'Cover'],
            ]))->toBeTrue();
            $file = (int) CIBlockElement::GetByID($f['event'])->Fetch()['DETAIL_PICTURE'];
            ContentLock::finish();
            putenv('CMS_MEDIA_ORIGIN=https://media.example.test');
            $manifest = ContentSnapshot::create(50);
            $items = json_decode(ContentSnapshot::page($manifest['snapshotId'], $manifest['token'], 0), true)['items'];
            $cover = $items[4]['cover'];
            expect($cover['url'])->toStartWith('https://media.example.test/upload/')
                ->and($cover['mediaType'])->toBe('image/png')
                ->and($cover['sizeBytes'])->toBe(filesize($path))
                ->and($cover['alt'])->toBe(['ru' => 'Обложка', 'en' => 'Cover']);
            foreach (['http://media.example.test', 'https://user:password@media.example.test', 'https://media.example.test/path', ''] as $invalid) {
                putenv('CMS_MEDIA_ORIGIN=' . $invalid);
                $db->queryExecute('UPDATE b_eventhub_content_snapshot_delivery SET CACHE_UNTIL=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)');
                expect(fn() => ContentSnapshot::create(50))->toThrow(DomainException::class);
            }
            putenv('CMS_MEDIA_ORIGIN=https://media.example.test');
            $db->queryExecute("UPDATE b_file SET FILE_SIZE=FILE_SIZE+1 WHERE ID=$file");
            try {
                expect(fn() => ContentSnapshot::create(50))->toThrow(DomainException::class)
                    ->and((int) $db->query('SELECT COUNT(*) AS TOTAL FROM b_eventhub_content_snapshot')->fetch()['TOTAL'])->toBe(1);
            } finally {
                $db->queryExecute("UPDATE b_file SET FILE_SIZE=FILE_SIZE-1 WHERE ID=$file");
            }
        } finally {
            putenv($origin === false ? 'CMS_MEDIA_ORIGIN' : 'CMS_MEDIA_ORIGIN=' . $origin);
            $db->queryExecute('DELETE FROM b_eventhub_content_snapshot');
            unlink($path);
        }
    });
});
