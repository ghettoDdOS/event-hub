<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class Cms
{
    public static function boot(): void
    {
        if (defined('SM_VERSION')) {
            return;
        }
        $_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
        $_SERVER['HTTP_HOST'] = getenv('CMS_HOST') ?: 'cms.scaffold-bitrix-cms.test';
        $_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'];
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/bitrix/admin/';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        define('NO_KEEP_STATISTIC', true);
        define('NOT_CHECK_PERMISSIONS', true);
        require '/var/www/html/bitrix/modules/main/include/prolog_before.php';
        if (!str_ends_with(\Bitrix\Main\Application::getConnection()->getDatabase(), '_test')
            && \Bitrix\Main\Application::getConnection()->getDatabase() !== 'cms_gate') {
            throw new \RuntimeException('Integration tests require a dedicated _test or cms_gate database');
        }
        if ($GLOBALS['USER']->Login(getenv('CMS_ADMIN_LOGIN') ?: 'cms_gate_admin', getenv('CMS_ADMIN_PASSWORD') ?: getenv('CMS_GATE_ADMIN_PASSWORD')) !== true) {
            throw new \RuntimeException('Test administrator login failed');
        }
        $modules = '/var/www/html/local/modules';
        if (!is_dir($modules)) {
            mkdir($modules, 0755, true);
        }
        if (!is_dir($modules . '/eventhub.content')) {
            symlink('/app/local/modules/eventhub.content', $modules . '/eventhub.content');
        }
    }
}
