<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\Runtime;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

function expectContentReadiness(bool $ready): void
{
    $result = Runtime::cli('content-ready');
    expect($result['code'])->toBe($ready ? 0 : 1)
        ->and($result['output'])->toBe($ready ? "CMS content structure ready\n" : '')
        ->and($result['errors'])->toBe($ready ? '' : "CMS content structure is not ready\n");
}

it('keeps base readiness independent of missing content and recovers after a missing property is restored', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        expect(Runtime::cli('ready')['code'])->toBe(0);
        expectContentReadiness(false);
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        expectContentReadiness(false);
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        expectContentReadiness(true);
        $events = ContentMigrationFixture::blocks()['events'];
        $property = ContentMigrationFixture::properties($events)['PROGRAM_EN'];
        expect((bool) CIBlockProperty::Delete((int) $property['ID']))->toBeTrue();
        expectContentReadiness(false);
        expect(Runtime::cli('ready')['code'])->toBe(0);
        (new Sprint\Migration\ContentStructure20261120000001())->up();
        expectContentReadiness(true);
    });
});

it('rejects incompatible property metadata instead of trusting its code', function (string $propertyCode, array $fields): void {
    ContentMigrationFixture::run(function (VersionManager $manager) use ($propertyCode, $fields): void {
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $blocks = ContentMigrationFixture::blocks();
        $property = ContentMigrationFixture::properties($blocks['events'])[$propertyCode];
        expect((new CIBlockProperty())->Update((int) $property['ID'], $fields))->toBeTrue();
        expectContentReadiness(false);
    });
})->with([
    'wrong scalar type' => ['PRICE_KOPECKS', ['PROPERTY_TYPE' => 'N']],
    'wrong rich text type' => ['PROGRAM_EN', ['USER_TYPE' => '']],
    'wrong link target' => ['VENUE', ['LINK_IBLOCK_ID' => 0]],
    'wrong multiplicity' => ['ORGANIZERS', ['MULTIPLE' => 'N']],
    'inactive property' => ['NAME_EN', ['ACTIVE' => 'N']],
]);

it('rejects unsafe persisted permissions without relying on the CLI administrator', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $events = ContentMigrationFixture::blocks()['events'];
        $permissions = CIBlock::GetGroupPermissions($events);
        $organizer = (int) CGroup::GetIDByCode('eventhub_content_organizer');
        CIBlock::SetPermission($events, $permissions + [$organizer => 'W']);
        expectContentReadiness(false);
        CIBlock::SetPermission($events, $permissions);
        expectContentReadiness(true);
        $marketer = (int) CGroup::GetIDByCode('eventhub_content_marketer');
        CIBlock::SetPermission($events, array_replace($permissions, [$marketer => 'X']));
        expectContentReadiness(false);
    });
});

it('fails safely for missing technical storage and recovers without reinstalling', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $db = Application::getConnection();
        $temporary = 'eh_readiness_binding_' . bin2hex(random_bytes(6));
        $db->renameTable('b_eventhub_content_organizer_binding', $temporary);
        try {
            expectContentReadiness(false);
            expect(Runtime::cli('ready')['code'])->toBe(0);
        } finally {
            $db->renameTable($temporary, 'b_eventhub_content_organizer_binding');
        }
        expectContentReadiness(true);
    });
});

it('rejects incompatible technical storage even when table and column names match', function (string $table, string $alter): void {
    ContentMigrationFixture::run(function (VersionManager $manager) use ($table, $alter): void {
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $db = Application::getConnection();
        $original = 'eh_readiness_original_' . bin2hex(random_bytes(6));
        $db->renameTable($table, $original);
        try {
            $db->queryExecute("CREATE TABLE $table LIKE $original");
            if ($table === 'b_eventhub_content_snapshot_item' && $alter !== 'ENGINE=InnoDB') {
                $db->queryExecute("ALTER TABLE $table ADD CONSTRAINT eh_readiness_snapshot_fk FOREIGN KEY (TOKEN_HASH) REFERENCES b_eventhub_content_snapshot (TOKEN_HASH) ON DELETE CASCADE");
            }
            $db->queryExecute("ALTER TABLE $table $alter");
            expectContentReadiness(false);
        } finally {
            if ($db->isTableExists($table)) {
                $db->queryExecute("DROP TABLE $table");
            }
            $db->renameTable($original, $table);
        }
        expectContentReadiness(true);
    });
})->with([
    'truncated UUID' => ['b_eventhub_content_protection', 'MODIFY EVENT_UUID CHAR(1) CHARACTER SET ascii COLLATE ascii_bin NOT NULL'],
    'nullable protection time' => ['b_eventhub_content_protection', 'MODIFY PROTECTED_AT DATETIME NULL'],
    'missing column' => ['b_eventhub_content_protection', 'DROP COLUMN PROTECTED_AT'],
    'missing primary identity' => ['b_eventhub_content_protection', 'DROP PRIMARY KEY'],
    'missing unique UUID' => ['b_eventhub_content_protection', 'DROP INDEX ux_eventhub_content_protection_uuid'],
    'truncated snapshot document' => ['b_eventhub_content_snapshot_item', 'MODIFY DOCUMENT VARCHAR(16) NOT NULL'],
    'missing snapshot relationship' => ['b_eventhub_content_snapshot_item', 'ENGINE=InnoDB'],
]);
