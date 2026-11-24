<?php

require '/app/vendor/autoload.php';
\EventHub\Content\Tests\Support\Cms::boot();
\Bitrix\Main\Loader::includeModule('sprint.migration');
AddEventHandler('sprint.migration', 'OnSearchConfigFiles', static fn () => __DIR__);
$status = 0;
try {
    (new \Sprint\Migration\Console([__FILE__, 'up', '--config=failure']))->executeConsoleCommand();
} catch (\Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    $config = \Sprint\Migration\ConfigManager::getInstance()->get('failure');
    (new \Sprint\Migration\VersionManager($config))->getVersionTable()->dropTable();
}
exit($status);
