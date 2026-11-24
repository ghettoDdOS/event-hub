<?php

declare(strict_types=1);

// This CLI is intentionally independent of Composer so bootstrap works before dev dependencies.
require_once __DIR__ . '/Artifact.php';

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\MysqliConnection;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\ModuleTable;
use EventHub\Cms\Artifact;

function cmsEnv(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException('Missing required configuration: ' . $name);
    }
    return $value;
}

function cmsBoot(): void
{
    $_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
    $_SERVER['HTTP_HOST'] = cmsEnv('CMS_HOST');
    $_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'];
    $_SERVER['SERVER_PORT'] = '443';
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['REQUEST_URI'] = '/bitrix/admin/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    define('NO_KEEP_STATISTIC', true);
    define('NOT_CHECK_PERMISSIONS', true);
    require '/var/www/html/bitrix/modules/main/include/prolog_before.php';
    if (!defined('SM_VERSION') || ModuleManager::getVersion('main') !== Artifact::MAIN_VERSION
        || !ModuleManager::isModuleInstalled('main')) {
        throw new RuntimeException('Unexpected or incomplete CMS core; no automatic upgrade or reset');
    }
}

try {
    $action = $argv[1] ?? 'ready';
    if ($action === 'artifact') {
        Artifact::verify($argv[2] ?? '');
        echo "Artifact verified\n";
        exit(0);
    }
    if (is_file('/var/lib/eventhub-cms/install-started')) {
        throw new RuntimeException('Partial installation: installer did not finish; preserve volumes and restore or explicitly reset disposable volumes');
    }
    if ($action === 'preflight') {
        if (cmsEnv('CMS_ACCEPT_LICENSE') !== 'yes') {
            throw new RuntimeException('Vendor license acceptance must be explicit');
        }
        foreach (['CMS_HOST', 'CMS_ADMIN_LOGIN', 'CMS_ADMIN_PASSWORD', 'CMS_ADMIN_EMAIL'] as $name) {
            cmsEnv($name);
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = new mysqli(cmsEnv('CMS_DB_HOST'), cmsEnv('CMS_DB_USER'), cmsEnv('CMS_DB_PASSWORD'), cmsEnv('CMS_DB_NAME'));
        $tables = $db->query('SHOW TABLES');
        if ($tables->num_rows === 0) {
            if (is_file('/var/www/html/bitrix/.settings.php')) {
                throw new RuntimeException('Partial installation: files/state exist but database is empty; restore a matching backup or explicitly reset disposable volumes');
            }
            echo "empty\n";
            exit(0);
        }
        if (!is_file('/var/www/html/bitrix/.settings.php')) {
            throw new RuntimeException('Partial installation: database is not empty but core settings are missing; restore matching files/database');
        }
        $main = $db->query("SELECT ID FROM b_module WHERE ID = 'main'");
        $admin = $db->query('SELECT U.ID FROM b_user U INNER JOIN b_user_group G ON G.USER_ID = U.ID WHERE G.GROUP_ID = 1 AND U.ACTIVE = \'Y\' LIMIT 1');
        if ($main->num_rows !== 1 || $admin->num_rows !== 1) {
            throw new RuntimeException('Partial installation: installer did not finish; preserve volumes and restore or explicitly reset disposable volumes');
        }
        echo "installed\n";
        exit(0);
    }
    cmsBoot();
    if ($action === 'configure' || $action === 'verify-admin') {
        $result = $GLOBALS['USER']->Login(cmsEnv('CMS_ADMIN_LOGIN'), cmsEnv('CMS_ADMIN_PASSWORD'));
        if ($result !== true || !$GLOBALS['USER']->IsAdmin()) {
            throw new RuntimeException('Configured administrator authentication failed; existing passwords were not changed');
        }
    }
    if ($action === 'configure') {
        Option::set('main', 'cookie_name', 'EVENTHUB_CMS');
        Option::set('main', 'cookie_domain', '');
        $installer = CModule::CreateModuleObject('eventhub.content');
        if (!$installer instanceof CModule) {
            throw new RuntimeException('Custom module installer is not available');
        }
        $installer->DoInstall();
    }
    if (!in_array($action, ['ready', 'content-ready', 'configure', 'verify-admin'], true)) {
        throw new RuntimeException('Unknown CMS operation');
    }
    if (!Loader::includeModule('eventhub.content')
        || !class_exists(\EventHub\Content\Module::class)
        || ModuleTable::getCount(['ID' => 'eventhub.content']) !== 1) {
        throw new RuntimeException('Custom module is not installed exactly once or D7 autoload failed');
    }
    $connection = Application::getConnection();
    if (!$connection instanceof MysqliConnection || $connection->getDatabase() !== cmsEnv('CMS_DB_NAME')) {
        throw new RuntimeException('Core database differs from the configured CMS database');
    }
    $admins = $connection->query("SELECT U.ID FROM b_user U INNER JOIN b_user_group G ON G.USER_ID = U.ID WHERE G.GROUP_ID = 1 AND U.ACTIVE = 'Y' LIMIT 1")->fetch();
    if ($admins === false) {
        throw new RuntimeException('CMS has no active administrator');
    }
    if ($action === 'content-ready') {
        if (!\EventHub\Content\ContentReadiness::isReady()) {
            throw new RuntimeException('CMS content structure is not ready');
        }
        echo "CMS content structure ready\n";
    } else {
        echo "CMS ready: main " . SM_VERSION . "; module eventhub.content; database connected\n";
    }
} catch (Throwable $error) {
    // Vendor exceptions can contain connection credentials. Only our diagnostics are emitted.
    $message = $error->getFile() === __FILE__ || $error->getFile() === __DIR__ . '/Artifact.php'
        ? $error->getMessage() : 'CMS operation failed; check configuration and local protected diagnostics';
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
