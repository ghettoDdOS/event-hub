<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use EventHub\Content\ContentLock;
use EventHub\Content\Tests\Support\Cms;

require '/app/vendor/autoload.php';
Cms::boot();
Loader::includeModule('iblock');
Loader::includeModule('eventhub.content');
$connection = Application::getConnection();
while (ob_get_level() > 0) {
    ob_end_clean();
}
$emit = static function (array $value): void {
    echo json_encode($value, JSON_THROW_ON_ERROR) . "\n";
    flush();
};
$emit(['ready' => true, 'connection' => (int) $connection->getResource()->thread_id]);
while (($line = fgets(STDIN)) !== false) {
    $command = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $action = $command['action'];
    if ($action === 'exit') {
        break;
    }
    $emit(['entered' => $action]);
    try {
        $result = match ($action) {
            'acquire' => ContentLock::acquire($command['timeout'] ?? 5),
            'finish' => ContentLock::finish(),
            'begin' => $connection->startTransaction(),
            'commit' => $connection->commitTransaction(),
            'rollback' => $connection->rollbackTransaction(),
            'raw-begin' => $connection->queryExecute('BEGIN'),
            'raw-rollback' => $connection->queryExecute('ROLLBACK'),
            'autocommit-off' => $connection->queryExecute('SET autocommit=0'),
            'autocommit-on' => $connection->queryExecute('SET autocommit=1'),
            'snapshot' => $connection->query('SELECT ID FROM b_module LIMIT 1')->fetch()['ID'],
            'savepoint' => $connection->queryExecute('SAVEPOINT test_owned_savepoint'),
            'release-savepoint' => $connection->queryExecute('RELEASE SAVEPOINT test_owned_savepoint'),
            'disconnect' => $connection->disconnect(),
            'broken-connection' => (static function () use ($connection, $command): void {
                $connection->getResource()->close();
                try {
                    ContentLock::{$command['method']}();
                } finally {
                    try {
                        $connection->disconnect();
                    } catch (Throwable) {
                        // The resource was deliberately closed outside D7; reset its connection flag.
                    }
                }
            })(),
            'release-once' => $connection->query("SELECT RELEASE_LOCK('eventhub.content." . substr(hash('sha256', $connection->getDatabase()), 0, 40) . "') AS RELEASED")->fetch()['RELEASED'],
            'lock-owner' => $connection->query("SELECT IS_USED_LOCK('eventhub.content." . substr(hash('sha256', $connection->getDatabase()), 0, 40) . "') AS OWNER")->fetch()['OWNER'],
            'snapshot-builder-lock' => $connection->query("SELECT GET_LOCK('eventhub.snapshot." . substr(hash('sha256', $connection->getDatabase()), 0, 40) . "',0) AS ACQUIRED")->fetch()['ACQUIRED'],
            'snapshot-source-block' => $connection->queryExecute('LOCK TABLES b_iblock_element_prop_s' . (int) $command['block'] . ' WRITE'),
            'unlock-tables' => $connection->queryExecute('UNLOCK TABLES'),
            'update' => (new CIBlockElement())->Update($command['id'], $command['fields']),
            'delete' => CIBlockElement::Delete($command['id']),
            'iblock-delete' => CIBlock::Delete($command['id']),
            'set' => CIBlockElement::SetPropertyValuesEx($command['id'], $command['block'], $command['values']),
            'set-single' => CIBlockElement::SetPropertyValues($command['id'], $command['block'], $command['value'], $command['code']),
            'price-migration' => (static function (): void {
                Loader::includeModule('sprint.migration');
                require_once '/app/local/php_interface/migrations/ContentPricePrecision20261120000002.php';
                (new Sprint\Migration\ContentPricePrecision20261120000002())->up();
            })(),
            'uninstall' => CModule::CreateModuleObject('eventhub.content')->DoUninstall(),
            default => throw new RuntimeException('Unsupported test command'),
        };
        $emit(['ok' => true, 'result' => $result]);
    } catch (Throwable $error) {
        $emit(['ok' => false, 'error' => $error::class]);
    }
}
