<?php

declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use EventHub\Content\Module;

require_once dirname(__DIR__) . '/lib/Module.php';
Loc::loadMessages(__FILE__);

final class eventhub_content extends CModule
{
    public function __construct()
    {
        $arModuleVersion = [];
        require __DIR__ . '/version.php';
        /** @var array{VERSION: string, VERSION_DATE: string} $arModuleVersion */
        $this->MODULE_ID = Module::ID;
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
        $this->MODULE_NAME = Loc::getMessage('EVENTHUB_CONTENT_NAME');
        $this->MODULE_DESCRIPTION = Loc::getMessage('EVENTHUB_CONTENT_DESCRIPTION');
        $this->PARTNER_NAME = 'EventHub';
    }

    public function DoInstall(): void
    {
        $this->assertAdministrator();
        if (!ModuleManager::isModuleInstalled(Module::ID)) {
            ModuleManager::registerModule(Module::ID);
        }
    }

    public function DoUninstall(): void
    {
        $this->assertAdministrator();
        Option::delete(Module::ID);
        if (ModuleManager::isModuleInstalled(Module::ID)) {
            ModuleManager::unRegisterModule(Module::ID);
        }
    }

    private function assertAdministrator(): void
    {
        if (!isset($GLOBALS['USER']) || !$GLOBALS['USER']->IsAdmin()) {
            throw new RuntimeException('Administrator permission is required');
        }
    }
}
