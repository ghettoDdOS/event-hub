<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use EventHub\Content\ContentLock;
use EventHub\Content\ContentSnapshot;
use EventHub\Content\SnapshotSource;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('reuses a five second handle but invalidates every entity kind and native property writes without changing issued bytes', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        ContentLock::finish();
        $current = ContentSnapshot::create(50);
        $db = Application::getConnection();
        try {
            expect(ContentSnapshot::create(50)['snapshotId'])->toBe($current['snapshotId']);
            foreach (['city', 'topic', 'venue', 'speaker', 'event'] as $kind) {
                $bytes = ContentSnapshot::page($current['snapshotId'], $current['token'], 0);
                expect((new CIBlockElement())->Update($f[$kind], ['NAME' => 'Changed ' . $kind]))->toBeTrue();
                ContentLock::finish();
                $next = ContentSnapshot::create(50);
                expect($next['snapshotId'])->not->toBe($current['snapshotId'])
                    ->and($next['checksum'])->not->toBe($current['checksum'])
                    ->and(ContentSnapshot::page($current['snapshotId'], $current['token'], 0))->toBe($bytes);
                $current = $next;
            }
            CIBlockElement::SetPropertyValues($f['city'], $f['blocks']['cities'], 'New current translation', 'NAME_EN');
            ContentLock::finish();
            $next = ContentSnapshot::create(50);
            expect($next['snapshotId'])->not->toBe($current['snapshotId']);
            $db->queryExecute('UPDATE b_eventhub_content_snapshot_delivery SET CACHE_UNTIL=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)');
            $afterTtl = ContentSnapshot::create(50);
            expect($afterTtl['snapshotId'])->not->toBe($next['snapshotId'])
                ->and($afterTtl['checksum'])->toBe($next['checksum']);
        } finally {
            $db->queryExecute('DELETE FROM b_eventhub_content_snapshot');
        }
    });
});

it('batches source reads independently of event count instead of issuing property or reference queries per element', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        ContentLock::finish();
        $db = Application::getConnection();
        $db->startTracker(true);
        try {
            $small = (new SnapshotSource($db, hrtime(true) + 1_800_000_000))->collect();
        } finally {
            $db->stopTracker();
        }
        $queries = count($db->getTracker()->getQueries());
        expect($small)->toHaveCount(5);
        for ($i = 0; $i < 16; ++$i) {
            expect((int) (new CIBlockElement())->Add(['IBLOCK_ID' => $f['blocks']['events'], 'NAME' => 'Batched event', 'ACTIVE' => 'Y', 'PROPERTY_VALUES' => $f['values']]))->toBeGreaterThan(0);
        }
        ContentLock::finish();
        $db->startTracker(true);
        try {
            $large = (new SnapshotSource($db, hrtime(true) + 1_800_000_000))->collect();
        } finally {
            $db->stopTracker();
        }
        expect($large)->toHaveCount(21)
            ->and(count($db->getTracker()->getQueries()))->toBe($queries);
    });
});
