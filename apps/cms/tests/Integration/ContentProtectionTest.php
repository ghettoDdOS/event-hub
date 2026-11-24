<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\EventManager;
use Bitrix\Main\DB\MysqliConnection;
use EventHub\Content\Tests\Support\AdminHttp;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('protects the first native publication permanently and retains complete content after hiding and archiving', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $id = $f['event'];
        $element = new CIBlockElement();
        $db = Application::getConnection();
        expect($element->Update($id, ['ACTIVE' => 'Y']))->toBeTrue();
        $marker = $db->query("SELECT * FROM b_eventhub_content_protection WHERE ELEMENT_ID=$id")->fetch();
        expect($marker)->not->toBeFalse()
            ->and($marker['EVENT_UUID'])->toBe(CIBlockElement::GetByID($id)->Fetch()['XML_ID']);
        try {
            $archive = CIBlockPropertyEnum::GetList([], ['IBLOCK_ID' => $f['blocks']['events'], 'CODE' => 'ARCHIVED', 'XML_ID' => 'Y'])->Fetch()['ID'];
            foreach ([['ACTIVE' => 'N'], ['PROPERTY_VALUES' => $f['values'] + ['ARCHIVED' => $archive]]] as $fields) {
                expect($element->Update($id, $fields))->toBeTrue()
                    ->and(CIBlockElement::Delete($id))->toBeFalse()
                    ->and($db->query("SELECT * FROM b_eventhub_content_protection WHERE ELEMENT_ID=$id")->fetch())->toEqual($marker)
                    ->and(ContentFixture::value($f['blocks']['events'], $id, 'NAME_EN'))->toBe('Same name');
                $GLOBALS['APPLICATION']->ResetException();
            }
            expect(ContentFixture::value($f['blocks']['events'], $id, 'ARCHIVED'))->toBe((string) $archive);
            expect(fn() => CIBlockElement::SetPropertyValuesEx($id, $f['blocks']['events'], ['NAME_EN' => '']))->toThrow(DomainException::class)
                ->and(CIBlock::Delete($f['blocks']['events']))->toBeFalse()
                ->and(CIBlockType::Delete('eventhub'))->toBeFalse();
            $GLOBALS['APPLICATION']->ResetException();
            foreach (['city', 'topic', 'speaker', 'venue'] as $key) {
                expect(CIBlockElement::Delete($f[$key]))->toBeFalse()
                    ->and(CIBlockElement::GetByID($f[$key])->Fetch())->not->toBeFalse();
                $GLOBALS['APPLICATION']->ResetException();
            }
            expect(fn() => CModule::CreateModuleObject('eventhub.content')->DoUninstall())->toThrow(RuntimeException::class);
        } finally {
            $db->queryExecute("DELETE FROM b_eventhub_content_protection WHERE ELEMENT_ID=$id");
        }
    });
});

it('rejects contradictory archive and publication flags through normal and direct property updates', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $element = new CIBlockElement();
        $archive = CIBlockPropertyEnum::GetList([], ['IBLOCK_ID' => $f['blocks']['events'], 'CODE' => 'ARCHIVED', 'XML_ID' => 'Y'])->Fetch()['ID'];
        expect($element->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        expect($element->Update($f['event'], ['NAME' => 'Contradictory', 'PROPERTY_VALUES' => $f['values'] + ['ARCHIVED' => $archive]]))->toBeFalse()
            ->and(CIBlockElement::GetByID($f['event'])->Fetch()['NAME'])->toBe('Same name')
            ->and(fn() => CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ARCHIVED' => $archive]))->toThrow(DomainException::class);
        $GLOBALS['APPLICATION']->ResetException();
    });
});

it('creates a marker before a native published Add becomes externally active and preserves deletion of never published drafts', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $element = new CIBlockElement();
        $published = (int) $element->Add(['IBLOCK_ID' => $f['blocks']['events'], 'ACTIVE' => 'Y', 'NAME' => 'Published Add', 'PROPERTY_VALUES' => $f['values']]);
        expect($published)->toBeGreaterThan(0);
        try {
            expect(CIBlockElement::GetByID($published)->Fetch()['ACTIVE'])->toBe('Y')
                ->and(Application::getConnection()->query("SELECT EVENT_UUID FROM b_eventhub_content_protection WHERE ELEMENT_ID=$published")->fetch())->not->toBeFalse()
                ->and(CIBlockElement::Delete($published))->toBeFalse();
            $GLOBALS['APPLICATION']->ResetException();
            expect(CIBlockElement::Delete($f['event']))->toBeTrue();
        } finally {
            Application::getConnection()->queryExecute("DELETE FROM b_eventhub_content_protection WHERE ELEMENT_ID=$published");
        }
    });
});

it('never exposes active Add before its marker and leaves a failed activation inactive but conservatively protected', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $observer = new MysqliConnection(Application::getConnection()->getConfiguration());
        $seen = [];
        $events = EventManager::getInstance();
        $inspect = $events->addEventHandlerCompatible('iblock', 'OnAfterIBlockElementAdd', static function (array &$fields) use ($f, $observer, &$seen): void {
            if ((int) $fields['IBLOCK_ID'] === $f['blocks']['events'] && !empty($fields['RESULT'])) {
                $id = (int) $fields['ID'];
                $seen[] = $observer->query("SELECT ACTIVE FROM b_iblock_element WHERE ID=$id")->fetch()['ACTIVE'];
            }
        }, false, 0);
        $veto = $events->addEventHandlerCompatible('iblock', 'OnBeforeIBlockElementUpdate', static function (array &$fields) use ($f): bool {
            return (int) ($fields['IBLOCK_ID'] ?? 0) !== $f['blocks']['events'] || ($fields['ACTIVE'] ?? '') !== 'Y';
        }, false, 250);
        try {
            expect((new CIBlockElement())->Add(['IBLOCK_ID' => $f['blocks']['events'], 'NAME' => 'Failed activation', 'ACTIVE' => 'Y', 'PROPERTY_VALUES' => $f['values']]))->toBeFalse()
                ->and($seen)->toBe(['N']);
            $row = CIBlockElement::GetList([], ['IBLOCK_ID' => $f['blocks']['events'], '=NAME' => 'Failed activation', 'CHECK_PERMISSIONS' => 'N'], false, false, ['ID', 'ACTIVE'])->Fetch();
            expect($row['ACTIVE'])->toBe('N')
                ->and(Application::getConnection()->query("SELECT ELEMENT_ID FROM b_eventhub_content_protection WHERE ELEMENT_ID=" . (int) $row['ID'])->fetch())->not->toBeFalse();
            $GLOBALS['APPLICATION']->ResetException();
        } finally {
            $events->removeEventHandler('iblock', 'OnAfterIBlockElementAdd', $inspect);
            $events->removeEventHandler('iblock', 'OnBeforeIBlockElementUpdate', $veto);
            $observer->disconnect();
        }
    });
});

it('publishes through the real native form and preserves local protections through bulk hide republish and mixed deletion', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $block = $f['blocks']['events'];
        $id = $f['event'];
        $properties = ContentMigrationFixture::properties($block);
        $posted = [];
        foreach ($f['values'] as $code => $value) {
            $posted[$properties[$code]['ID']] = $value;
        }
        $http = new AdminHttp();
        $http->login(getenv('CMS_ADMIN_LOGIN'), getenv('CMS_ADMIN_PASSWORD'));
        $edit = "/bitrix/admin/iblock_element_edit.php?IBLOCK_ID=$block&type=eventhub&ID=$id&lang=en";
        $page = $http->request($edit);
        $http->request($edit, ['Update' => 'Y', 'apply' => 'Y', 'sessid' => AdminHttp::csrf($page), 'NAME' => 'Native publication', 'ACTIVE' => 'Y', 'PROP' => $posted]);
        expect(CIBlockElement::GetByID($id)->Fetch()['ACTIVE'])->toBe('Y')
            ->and(Application::getConnection()->query("SELECT EVENT_UUID FROM b_eventhub_content_protection WHERE ELEMENT_ID=$id")->fetch())->not->toBeFalse();
        $list = "/bitrix/admin/iblock_element_admin.php?IBLOCK_ID=$block&type=eventhub&lang=en";
        foreach (['deactivate' => 'N', 'activate' => 'Y'] as $action => $active) {
            $page = $http->request($list);
            $http->request($list, ['sessid' => AdminHttp::csrf($page), 'action' => $action, 'ID' => [$id]]);
            expect(CIBlockElement::GetByID($id)->Fetch()['ACTIVE'])->toBe($active)
                ->and(ContentFixture::value($block, $id, 'NAME_EN'))->toBe('Same name');
        }
        $draft = (int) (new CIBlockElement())->Add(['IBLOCK_ID' => $block, 'NAME' => 'Disposable draft', 'ACTIVE' => 'N']);
        expect($draft)->toBeGreaterThan(0);
        $page = $http->request($list);
        $http->request($list, ['sessid' => AdminHttp::csrf($page), 'action' => 'delete', 'ID' => [$id, $draft]]);
        expect(CIBlockElement::GetByID($id)->Fetch())->not->toBeFalse()
            ->and(CIBlockElement::GetByID($draft)->Fetch())->toBeFalse();
    });
});
