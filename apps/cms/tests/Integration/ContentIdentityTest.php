<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use EventHub\Content\Tests\Support\AdminHttp;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\IblockFixture;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('generates separate UUIDs for every content kind and copies instead of accepting a supplied identity', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $identities = [];
        foreach (ContentMigrationFixture::blocks() as $code => $block) {
            $element = new CIBlockElement();
            $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => $code, 'ACTIVE' => 'N', 'XML_ID' => 'untrusted-input']);
            expect($id)->toBeGreaterThan(0);
            $row = CIBlockElement::GetByID($id)->Fetch();
            $uuid = $row['XML_ID'];
            expect((bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $uuid))->toBeTrue();
            $copy = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Copy', 'ACTIVE' => 'N', 'XML_ID' => $uuid]);
            expect($copy)->toBeGreaterThan(0);
            $copyUuid = CIBlockElement::GetByID($copy)->Fetch()['XML_ID'];
            expect($copyUuid)->not->toBe($uuid);
            $identities[] = $uuid;
            $identities[] = $copyUuid;
        }
        expect(array_unique($identities))->toHaveCount(10);
    });
});

it('rejects identity tampering before applying other fields while preserving normal edits', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['cities'];
        $element = new CIBlockElement();
        $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Original', 'ACTIVE' => 'N']);
        expect($id)->toBeGreaterThan(0);
        $uuid = CIBlockElement::GetByID($id)->Fetch()['XML_ID'];
        foreach ([
            ['XML_ID' => 'altered'],
            ['XML_ID' => ''],
            ['~XML_ID' => "'raw-bypass'"],
            ['xml_id' => 'lowercase-bypass'],
        ] as $change) {
            expect($element->Update($id, ['NAME' => 'Must not change'] + $change))->toBeFalse()
                ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Original')
                ->and(CIBlockElement::GetByID($id)->Fetch()['XML_ID'])->toBe($uuid);
            $GLOBALS['APPLICATION']->ResetException();
        }
        expect($element->Update($id, ['NAME' => 'Edited', 'XML_ID' => $uuid]))->toBeTrue()
            ->and(CIBlockElement::GetByID($id)->Fetch()['XML_ID'])->toBe($uuid);
        IblockFixture::run(function (IblockFixture $other): void {
            $id = (int) (new CIBlockElement())->Add(['IBLOCK_ID' => $other->iblockId, 'NAME' => 'Unrelated', 'XML_ID' => 'external-id']);
            expect($id)->toBeGreaterThan(0)
                ->and(CIBlockElement::GetByID($id)->Fetch()['XML_ID'])->toBe('external-id');
        });
    });
});

it('keeps native canonical iblock changes inert and prevents raw moves into the content namespace', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $target = ContentMigrationFixture::blocks()['cities'];
        IblockFixture::run(function (IblockFixture $other) use ($target): void {
            $element = new CIBlockElement();
            $id = (int) $element->Add(['IBLOCK_ID' => $other->iblockId, '~IBLOCK_ID' => (string) $target, 'NAME' => 'External', 'XML_ID' => 'external-id']);
            expect($id)->toBeGreaterThan(0)
                ->and((int) CIBlockElement::GetByID($id)->Fetch()['IBLOCK_ID'])->toBe($other->iblockId);
            expect($element->Update($id, ['IBLOCK_ID' => $target]))->toBeTrue()
                ->and((int) CIBlockElement::GetByID($id)->Fetch()['IBLOCK_ID'])->toBe($other->iblockId);
            foreach ([
                ['~IBLOCK_ID' => (string) $target],
                ['~iblock_id' => "($target + 0)"],
                ['~IBLOCK_ID' => (string) $other->iblockId],
                ['~IBLOCK_ID' => null],
            ] as $change) {
                try {
                    $updated = $element->Update($id, ['NAME' => 'Must not change'] + $change);
                    $row = CIBlockElement::GetByID($id)->Fetch();
                    expect((int) $row['IBLOCK_ID'])->toBe($other->iblockId)
                        ->and($updated)->toBeFalse()
                        ->and($row['NAME'])->toBe('External')
                        ->and($row['XML_ID'])->toBe('external-id');
                } finally {
                    Application::getConnection()->queryExecute("UPDATE b_iblock_element SET IBLOCK_ID = {$other->iblockId} WHERE ID = $id");
                    $GLOBALS['APPLICATION']->ResetException();
                }
            }
            expect($element->Update($id, ['NAME' => 'Edited external', 'XML_ID' => 'edited-external-id']))->toBeTrue()
                ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Edited external')
                ->and(CIBlockElement::GetByID($id)->Fetch()['XML_ID'])->toBe('edited-external-id');
            $content = (int) $element->Add(['IBLOCK_ID' => $target, 'NAME' => 'Content city']);
            expect($content)->toBeGreaterThan(0);
            expect($element->Update($content, ['IBLOCK_ID' => $other->iblockId]))->toBeTrue()
                ->and((int) CIBlockElement::GetByID($content)->Fetch()['IBLOCK_ID'])->toBe($target);
            expect($element->Update($content, ['~IBLOCK_ID' => (string) $other->iblockId]))->toBeFalse()
                ->and((int) CIBlockElement::GetByID($content)->Fetch()['IBLOCK_ID'])->toBe($target);
            $GLOBALS['APPLICATION']->ResetException();
        });
    });
});

it('makes UUID read only on native RU and EN forms and creates a new identity through the copy form', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['cities'];
        $id = (int) (new CIBlockElement())->Add(['IBLOCK_ID' => $block, 'NAME' => 'Original city']);
        expect($id)->toBeGreaterThan(0);
        $uuid = CIBlockElement::GetByID($id)->Fetch()['XML_ID'];
        $db = Application::getConnection();
        $original = $db->query("SELECT VALUE FROM b_option WHERE MODULE_ID = 'iblock' AND NAME = 'show_xml_id' AND SITE_ID IS NULL")->fetch();
        $originalSiteOptions = $db->query("SELECT * FROM b_option_site WHERE MODULE_ID = 'iblock' AND NAME = 'show_xml_id' ORDER BY SITE_ID")->fetchAll();
        Option::set('iblock', 'show_xml_id', 'Y');
        try {
            $http = new AdminHttp();
            $http->login(getenv('CMS_ADMIN_LOGIN'), getenv('CMS_ADMIN_PASSWORD'));
            foreach (['ru', 'en'] as $language) {
                $edit = "/bitrix/admin/iblock_element_edit.php?IBLOCK_ID=$block&type=eventhub&ID=$id&lang=$language";
                $page = $http->request($edit);
                $document = new DOMDocument();
                $previous = libxml_use_internal_errors(true);
                try {
                    $document->loadHTML($page);
                    $inputs = (new DOMXPath($document))->query('//input[@name="XML_ID" and @type="text"]');
                    expect($inputs->length)->toBe(1)
                        ->and($inputs->item(0)->hasAttribute('readonly'))->toBeTrue()
                        ->and(AdminHttp::input($page, 'XML_ID'))->toBe($uuid)
                        ->and(AdminHttp::input($page, 'NAME'))->toBe('Original city');
                } finally {
                    libxml_clear_errors();
                    libxml_use_internal_errors($previous);
                }
            }
            $copy = "/bitrix/admin/iblock_element_edit.php?IBLOCK_ID=$block&type=eventhub&ID=$id&lang=en&action=copy";
            $page = $http->request($copy);
            $document = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try {
                $document->loadHTML($page);
                $action = $document->getElementById("form_element_{$block}_form")->getAttribute('action');
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            $http->request($action, [
                'Update' => 'Y', 'apply' => 'Y', 'sessid' => AdminHttp::csrf($page),
                'NAME' => 'HTTP copy', 'XML_ID' => $uuid, 'ACTIVE' => 'Y', 'copyID' => (string) $id,
            ]);
            $rows = CIBlockElement::GetList([], ['IBLOCK_ID' => $block, '=NAME' => 'HTTP copy', 'CHECK_PERMISSIONS' => 'N'], false, false, ['ID', 'XML_ID']);
            $row = $rows->Fetch();
            expect($row !== false)->toBeTrue();
            expect($row['XML_ID'])->not->toBe($uuid)
                ->and($rows->Fetch())->toBeFalse()
                ->and(CIBlockElement::GetByID($id)->Fetch()['XML_ID'])->toBe($uuid);
        } finally {
            if ($original === false) {
                Option::delete('iblock', ['name' => 'show_xml_id', 'site_id' => '']);
            } else {
                Option::set('iblock', 'show_xml_id', $original['VALUE']);
            }
            expect($db->query("SELECT VALUE FROM b_option WHERE MODULE_ID = 'iblock' AND NAME = 'show_xml_id' AND SITE_ID IS NULL")->fetch())->toBe($original)
                ->and($db->query("SELECT * FROM b_option_site WHERE MODULE_ID = 'iblock' AND NAME = 'show_xml_id' ORDER BY SITE_ID")->fetchAll())->toBe($originalSiteOptions);
        }
    });
});
