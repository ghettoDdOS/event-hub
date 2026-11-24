<?php

declare(strict_types=1);

use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;

try {
    $command = $argv[1] ?? '';
    if (PHP_SAPI !== 'cli' || !in_array($command, ['install', 'up', 'list', 'config', 'demo'], true) || count($argv) !== 2) {
        throw new RuntimeException('Use migrations install, up, list, config or demo from the CMS CLI');
    }
    $_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
    $_SERVER['HTTP_HOST'] = getenv('CMS_HOST');
    $_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'];
    $_SERVER['REQUEST_URI'] = '/bitrix/admin/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    define('NOT_CHECK_PERMISSIONS', true);
    if (!is_file('/app/vendor/autoload.php')) {
        throw new RuntimeException('Prepare locked Composer dependencies before running migrations');
    }
    require_once '/app/vendor/autoload.php';
    require '/var/www/html/bitrix/modules/main/include/prolog_before.php';
    $connection = Application::getConnection();
    if (ModuleManager::getVersion('main') !== '26.150.0'
        || !$connection instanceof MysqliConnection
        || $connection->getDatabase() !== getenv('CMS_DB_NAME')
        || $GLOBALS['USER']->Login(getenv('CMS_ADMIN_LOGIN'), getenv('CMS_ADMIN_PASSWORD')) !== true
        || !$GLOBALS['USER']->IsAdmin()) {
        throw new RuntimeException('Migration prerequisites failed; core and administrator must match the prepared CMS');
    }
    $module = '/var/www/html/local/modules/sprint.migration';
    $files = [
        'admin/sprint_migrations.php',
        'gadgets/sprint.migration/dashboard/index.php',
        'gadgets/sprint.migration/dashboard/includes/errors.php',
        'gadgets/sprint.migration/dashboard/includes/interface.php',
        'gadgets/sprint.migration/dashboard/includes/style.php',
    ];
    if ($command === 'install' && !ModuleManager::isModuleInstalled('sprint.migration')) {
        foreach ($files as $file) {
            if (file_exists('/var/www/html/bitrix/' . $file) || is_link('/var/www/html/bitrix/' . $file)) {
                throw new RuntimeException('Migration installer target exists; no overwrite is permitted');
            }
        }
        $installer = CModule::CreateModuleObject('sprint.migration');
        if (!$installer instanceof CModule || $installer->MODULE_VERSION !== '5.16.1') {
            throw new RuntimeException('Expected locked sprint.migration 5.16.1');
        }
        $installer->DoInstall();
    }
    if (!Loader::includeModule('sprint.migration') || Sprint\Migration\Module::getVersion() !== '5.16.1') {
        throw new RuntimeException('Install the locked migration module explicitly before applying migrations');
    }
    Sprint\Migration\Module::checkHealth();
    foreach ($files as $file) {
        $target = '/var/www/html/bitrix/' . $file;
        if (!is_file($target) || is_link($target) || hash_file('sha256', $target) !== hash_file('sha256', $module . '/install/' . $file)) {
            throw new RuntimeException('Migration installer files differ; preserve runtime and inspect manually');
        }
    }
    if ($command === 'install') {
        echo "sprint.migration 5.16.1 ready; five installer files verified\n";
    } else {
        if ($command === 'up' || $command === 'demo') {
            if (!Loader::includeModule('eventhub.content')) {
                throw new RuntimeException('Install content protection before applying content migrations');
            }
            \EventHub\Content\ContentMutation::acquire();
            \EventHub\Content\ContentLock::requireIdle();
        }
        if ($command === 'demo') {
            require_once '/app/local/php_interface/demo/ContentDemo20261120000003.php';
            Sprint\Migration\ContentDemo20261120000003::assertEnvironment($connection->getDatabase());
            $manager = new Sprint\Migration\VersionManager(new Sprint\Migration\VersionConfig('content_demo', [
                'migration_dir' => '/app/local/php_interface/demo',
                'migration_dir_absolute' => true,
                'migration_table' => 'eventhub_content_demo_migrations',
            ]));
            $version = 'ContentDemo20261120000003';
            $meta = $manager->getVersionByName($version);
            if (!$meta || ($meta['status'] !== Sprint\Migration\Enum\VersionEnum::STATUS_INSTALLED && !$manager->startMigration($version))) {
                throw new RuntimeException('Demo content migration failed; preserve data for diagnosis');
            }
        } else {
            (new Sprint\Migration\Console($argv))->executeConsoleCommand();
        }
    }
} catch (Throwable $error) {
    // Upstream exceptions may contain connection diagnostics; do not expose them.
    fwrite(STDERR, $error->getFile() === __FILE__ ? $error->getMessage() . "\n" : "Migration operation failed; inspect protected diagnostics\n");
    exit(1);
}
