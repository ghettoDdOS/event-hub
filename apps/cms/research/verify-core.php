<?php

declare(strict_types=1);

$_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
$_SERVER['HTTP_HOST'] = 'cms.scaffold-bitrix-cms.test';
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'];
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['REQUEST_URI'] = '/bitrix/admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require '/var/www/html/bitrix/modules/main/include/prolog_before.php';

if (!\Bitrix\Main\ModuleManager::isModuleInstalled('main')) {
    throw new RuntimeException('Main module is not installed');
}
$login = $GLOBALS['USER']->Login('cms_gate_admin', getenv('CMS_GATE_ADMIN_PASSWORD'));
if ($login !== true || !$GLOBALS['USER']->IsAdmin()) {
    throw new RuntimeException('Configured administrator authentication failed');
}
$connection = \Bitrix\Main\Application::getConnection();
echo json_encode([
    'main' => SM_VERSION,
    'php' => PHP_VERSION,
    'db' => $connection->getVersion(),
    'admin_authenticated' => true,
    'modules' => \Bitrix\Main\ModuleTable::getCount(),
    'users' => \Bitrix\Main\UserTable::getCount(),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
