<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleTable;
use EventHub\Content\Tests\Support\Cms;

require '/app/vendor/autoload.php';
Cms::boot();
$db = Application::getConnection();
$snapshot = '/var/lib/eventhub-cms/persistence-test.json';
$upload = '/var/www/html/upload/eventhub-persistence-test.txt';
$action = $argv[1] ?? 'verify';
$password = $db->query('SELECT PASSWORD FROM b_user WHERE ID = 1')->fetch()['PASSWORD'];
if ($action === 'seed') {
    if (is_file($snapshot) || is_file($upload) || Option::get('eventhub.persistence_test', 'preserve', '') !== '') {
        throw new RuntimeException('Refusing to overwrite existing persistence fixture');
    }
    umask(0077);
    file_put_contents($snapshot, json_encode(['password' => $password], JSON_THROW_ON_ERROR));
    file_put_contents($upload, 'persistent CMS upload');
    Option::set('eventhub.persistence_test', 'preserve', 'persistent CMS data');
    echo "Persistence fixture created in test database/upload/state\n";
    exit(0);
}
$before = json_decode(file_get_contents($snapshot), true, flags: JSON_THROW_ON_ERROR);
$sentinel = $db->query("SELECT VALUE FROM b_option WHERE MODULE_ID = 'eventhub.persistence_test' AND NAME = 'preserve'")->fetch();
if (!hash_equals($before['password'], $password)
    || ($sentinel['VALUE'] ?? null) !== 'persistent CMS data'
    || file_get_contents($upload) !== 'persistent CMS upload'
    || ModuleTable::getCount(['ID' => 'eventhub.content']) !== 1) {
    throw new RuntimeException('Persistence check failed; no credentials printed or reset performed');
}
foreach (['/bitrix/.settings.php' => 'settings.php', '/bitrix/php_interface/dbconn.php' => 'dbconn.php'] as $link => $name) {
    $target = '/var/lib/eventhub-cms/settings/' . $name;
    if (readlink('/var/www/html' . $link) !== $target || (fileperms($target) & 0777) !== 0600) {
        throw new RuntimeException('Runtime settings are not private and separated from core');
    }
}
if (readlink('/var/www/html/bitrix/.settings_extra.php') !== '/app/bootstrap/settings-extra.php') {
    throw new RuntimeException('Own secure configuration is not connected');
}
if ($action === 'cleanup') {
    Option::delete('eventhub.persistence_test');
    unlink($upload);
    unlink($snapshot);
} elseif ($action !== 'verify') {
    throw new RuntimeException('Unknown persistence probe action');
}
echo "Persistence verified: password unchanged; DB/upload/state retained; one module; settings private\n";
