<?php

declare(strict_types=1);

use Bitrix\Main\ModuleManager;
use EventHub\Content\Tests\Support\Cms;

beforeAll(fn() => Cms::boot());

it('rejects lifecycle changes without administrator rights', function (): void {
    $installer = CModule::CreateModuleObject('eventhub.content');
    $installed = ModuleManager::isModuleInstalled('eventhub.content');
    $GLOBALS['USER']->Logout();
    try {
        expect(fn() => $installer->DoInstall())->toThrow(RuntimeException::class, 'Administrator permission')
            ->and(fn() => $installer->DoUninstall())->toThrow(RuntimeException::class, 'Administrator permission')
            ->and(ModuleManager::isModuleInstalled('eventhub.content'))->toBe($installed);
    } finally {
        $GLOBALS['USER']->Login(
            getenv('CMS_ADMIN_LOGIN') ?: 'cms_gate_admin',
            getenv('CMS_ADMIN_PASSWORD') ?: getenv('CMS_GATE_ADMIN_PASSWORD'),
        );
    }
});
