<?php

declare(strict_types=1);

use Bitrix\Main\ModuleManager;
use Bitrix\Main\Application;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('rejects lifecycle changes without administrator rights', function (): void {
    $installer = CModule::CreateModuleObject('eventhub.content');
    $installed = ModuleManager::isModuleInstalled('eventhub.content');
    $connection = Application::getConnection();
    $handlers = $connection->query("SELECT COUNT(*) AS TOTAL FROM b_module_to_module WHERE TO_MODULE_ID = 'eventhub.content'")->fetch()['TOTAL'];
    $GLOBALS['USER']->Logout();
    try {
        expect(fn() => $installer->DoInstall())->toThrow(RuntimeException::class, 'Administrator permission')
            ->and(fn() => $installer->DoUninstall())->toThrow(RuntimeException::class, 'Administrator permission')
            ->and(ModuleManager::isModuleInstalled('eventhub.content'))->toBe($installed)
            ->and($connection->query("SELECT COUNT(*) AS TOTAL FROM b_module_to_module WHERE TO_MODULE_ID = 'eventhub.content'")->fetch()['TOTAL'])->toBe($handlers);
    } finally {
        $GLOBALS['USER']->Login(
            getenv('CMS_ADMIN_LOGIN') ?: 'cms_gate_admin',
            getenv('CMS_ADMIN_PASSWORD') ?: getenv('CMS_GATE_ADMIN_PASSWORD'),
        );
    }
});

it('refuses administrator uninstall before removing any handler or option after real publication and hiding', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        $installer = CModule::CreateModuleObject('eventhub.content');
        $installer->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $element = new CIBlockElement();
        expect($element->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue()
            ->and($element->Update($f['event'], ['ACTIVE' => 'N']))->toBeTrue();
        $db = Application::getConnection();
        $handlers = $db->query("SELECT * FROM b_module_to_module WHERE TO_MODULE_ID='eventhub.content' ORDER BY ID")->fetchAll();
        Bitrix\Main\Config\Option::set('eventhub.content', 'uninstall_gate', 'preserved');
        try {
            expect(fn() => $installer->DoUninstall())->toThrow(RuntimeException::class)
                ->and(ModuleManager::isModuleInstalled('eventhub.content'))->toBeTrue()
                ->and($db->query("SELECT * FROM b_module_to_module WHERE TO_MODULE_ID='eventhub.content' ORDER BY ID")->fetchAll())->toEqual($handlers)
                ->and(Bitrix\Main\Config\Option::get('eventhub.content', 'uninstall_gate'))->toBe('preserved')
                ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'NAME_EN'))->toBe('Same name')
                ->and(CIBlockElement::Delete($f['event']))->toBeFalse();
            $GLOBALS['APPLICATION']->ResetException();
        } finally {
            Bitrix\Main\Config\Option::delete('eventhub.content', ['name' => 'uninstall_gate']);
        }
    });
});
