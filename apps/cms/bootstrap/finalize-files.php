<?php

declare(strict_types=1);

$root = '/var/www/html';
$settings = '/var/lib/eventhub-cms/settings';
foreach ([
    '/bitrix/.settings.php' => 'settings.php',
    '/bitrix/php_interface/dbconn.php' => 'dbconn.php',
] as $source => $name) {
    if (!is_link($root . $source)) {
        if (!is_file($root . $source) || !rename($root . $source, $settings . '/' . $name)) {
            throw new RuntimeException('Cannot preserve runtime settings');
        }
        chmod($settings . '/' . $name, 0600);
        symlink($settings . '/' . $name, $root . $source);
    }
}
if (!is_link($root . '/bitrix/.settings_extra.php')) {
    symlink('/app/bootstrap/settings-extra.php', $root . '/bitrix/.settings_extra.php');
}
if (!copy('/app/public/index.php', $root . '/index.php')) {
    throw new RuntimeException('Cannot finalize the public entrypoint');
}
chmod($root . '/index.php', 0644);
foreach (['install-state.json', 'install-last.html', 'start.tar.gz'] as $file) {
    if (is_file('/var/lib/eventhub-cms/' . $file)) {
        unlink('/var/lib/eventhub-cms/' . $file);
    }
}
