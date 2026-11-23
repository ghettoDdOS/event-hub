<?php

declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\Application;
use Bitrix\Main\EventManager;
use Bitrix\Main\DB\MysqliConnection;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\ModuleTable;
use EventHub\Content\Module;
use EventHub\Content\AdminForm;
use EventHub\Content\ContentIdentity;
use EventHub\Content\ContentSafety;
use EventHub\Content\ContentTime;
use EventHub\Content\ContentValidation;
use EventHub\Content\ContentMutation;
use EventHub\Content\ContentPublication;
use EventHub\Content\ContentLock;
use EventHub\Content\Protection;
use EventHub\Content\Storage\ProtectionTable;

require_once dirname(__DIR__) . '/lib/Module.php';
require_once dirname(__DIR__) . '/lib/ContentLock.php';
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
        ContentLock::acquire();
        ContentLock::requireIdle();
        $schema = file_get_contents(__DIR__ . '/mysql/install.sql');
        $connection = Application::getConnection();
        if (!$connection instanceof MysqliConnection || $schema === false || $connection->executeSqlBatch($schema, true) !== []) {
            throw new RuntimeException('Content storage installation failed; preserve existing data and retry after diagnosis');
        }
        $binding = $connection->query("SELECT COLUMN_TYPE, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'b_eventhub_content_organizer_binding' AND COLUMN_NAME = 'ORGANIZER_ID'")->fetch();
        if ($binding && $binding['COLUMN_TYPE'] === 'char(36)' && $binding['COLLATION_NAME'] === 'ascii_bin') {
            // Only widen the known initial schema; never recreate a table containing bindings.
            $connection->queryExecute('ALTER TABLE b_eventhub_content_organizer_binding MODIFY ORGANIZER_ID VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
            $binding = $connection->query("SELECT COLUMN_TYPE, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'b_eventhub_content_organizer_binding' AND COLUMN_NAME = 'ORGANIZER_ID'")->fetch();
        }
        if (!$binding || $binding['COLUMN_TYPE'] !== 'varchar(128)' || $binding['COLLATION_NAME'] !== 'utf8mb4_bin') {
            throw new RuntimeException('Unsupported organizer binding storage; preserve existing data for diagnosis');
        }
        if ($connection->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'b_eventhub_content_snapshot' AND COLUMN_NAME = 'EVENT_COUNT'")->fetch()) {
            $connection->queryExecute('ALTER TABLE b_eventhub_content_snapshot CHANGE EVENT_COUNT ITEM_COUNT INT UNSIGNED NOT NULL');
        }
        if ($connection->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'b_eventhub_content_snapshot_item' AND COLUMN_NAME = 'EVENT_UUID'")->fetch()) {
            $connection->queryExecute('ALTER TABLE b_eventhub_content_snapshot_item CHANGE EVENT_UUID ITEM_UUID CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
        }
        if (ModuleTable::getByPrimary(Module::ID)->fetch() === false) {
            ModuleManager::registerModule(Module::ID);
        }
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentMutation::class, 'beforeAdd', 1);
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentMutation::class, 'beforeUpdate', 1);
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnIBlockElementSetPropertyValues', Module::ID, ContentMutation::class, 'properties', 1);
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnIBlockElementSetPropertyValuesEx', Module::ID, ContentMutation::class, 'properties', 1);
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementDelete', Module::ID, Protection::class, 'beforeElementDelete');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockDelete', Module::ID, Protection::class, 'beforeIblockDelete');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentIdentity::class, 'beforeAdd');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentIdentity::class, 'beforeUpdate');
        EventManager::getInstance()->registerEventHandlerCompatible('main', 'OnAdminTabControlBegin', Module::ID, AdminForm::class, 'beforeShow');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentSafety::class, 'beforeAdd');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentSafety::class, 'beforeUpdate');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnIBlockElementSetPropertyValues', Module::ID, ContentSafety::class, 'propertyValues');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnIBlockElementSetPropertyValuesEx', Module::ID, ContentSafety::class, 'propertyValuesEx');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentTime::class, 'beforeAdd');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentTime::class, 'beforeUpdate');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnIBlockElementSetPropertyValues', Module::ID, ContentTime::class, 'propertyValues');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnIBlockElementSetPropertyValuesEx', Module::ID, ContentTime::class, 'propertyValuesEx');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentValidation::class, 'beforeAdd');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentValidation::class, 'beforeUpdate');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnIBlockElementSetPropertyValues', Module::ID, ContentValidation::class, 'propertyValues');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnIBlockElementSetPropertyValuesEx', Module::ID, ContentValidation::class, 'propertyValuesEx');
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentPublication::class, 'beforeAdd', 200);
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnAfterIBlockElementAdd', Module::ID, ContentPublication::class, 'afterAdd', 1);
        EventManager::getInstance()->registerEventHandlerCompatible('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentPublication::class, 'beforeUpdate', 200);
    }

    public function DoUninstall(): void
    {
        $this->assertAdministrator();
        ContentLock::acquire();
        if (ModuleTable::getByPrimary(Module::ID)->fetch() !== false) {
            $connection = Application::getConnection();
            if (!$connection instanceof MysqliConnection
                || !$connection->isTableExists('b_eventhub_content_protection')
                || !Loader::includeModule(Module::ID)) {
                throw new RuntimeException('Cannot verify content protection; preserve the installed module');
            }
            ContentMutation::acquire();
            if (ProtectionTable::getList(['select' => ['ELEMENT_ID'], 'limit' => 1])->fetch() !== false) {
                throw new RuntimeException(Loc::getMessage('EVENTHUB_CONTENT_UNINSTALL_PROTECTED'));
            }
        }
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentMutation::class, 'beforeAdd');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentMutation::class, 'beforeUpdate');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnIBlockElementSetPropertyValues', Module::ID, ContentMutation::class, 'properties');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnIBlockElementSetPropertyValuesEx', Module::ID, ContentMutation::class, 'properties');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementDelete', Module::ID, Protection::class, 'beforeElementDelete');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockDelete', Module::ID, Protection::class, 'beforeIblockDelete');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentIdentity::class, 'beforeAdd');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentIdentity::class, 'beforeUpdate');
        EventManager::getInstance()->unRegisterEventHandler('main', 'OnAdminTabControlBegin', Module::ID, AdminForm::class, 'beforeShow');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentSafety::class, 'beforeAdd');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentSafety::class, 'beforeUpdate');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnIBlockElementSetPropertyValues', Module::ID, ContentSafety::class, 'propertyValues');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnIBlockElementSetPropertyValuesEx', Module::ID, ContentSafety::class, 'propertyValuesEx');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentTime::class, 'beforeAdd');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentTime::class, 'beforeUpdate');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnIBlockElementSetPropertyValues', Module::ID, ContentTime::class, 'propertyValues');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnIBlockElementSetPropertyValuesEx', Module::ID, ContentTime::class, 'propertyValuesEx');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentValidation::class, 'beforeAdd');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentValidation::class, 'beforeUpdate');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnIBlockElementSetPropertyValues', Module::ID, ContentValidation::class, 'propertyValues');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnIBlockElementSetPropertyValuesEx', Module::ID, ContentValidation::class, 'propertyValuesEx');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementAdd', Module::ID, ContentPublication::class, 'beforeAdd');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnAfterIBlockElementAdd', Module::ID, ContentPublication::class, 'afterAdd');
        EventManager::getInstance()->unRegisterEventHandler('iblock', 'OnBeforeIBlockElementUpdate', Module::ID, ContentPublication::class, 'beforeUpdate');
        Option::delete(Module::ID);
        if (ModuleTable::getByPrimary(Module::ID)->fetch() !== false) {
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
