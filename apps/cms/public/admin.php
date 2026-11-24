<?php

declare(strict_types=1);

use Bitrix\Main\Context;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Loader;
use EventHub\Content\AdminPage;

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
$available = Loader::includeModule('iblock') && Loader::includeModule('eventhub.content');
$request = Context::getCurrent()->getRequest();
if (!$request instanceof HttpRequest) {
    throw new LogicException('An HTTP request is required');
}
$result = null;
if ($available && $request->isPost()) {
    try {
        $token = $request->getPost('sessid');
        if (!is_string($token) || !hash_equals(bitrix_sessid(), $token) || !check_bitrix_sessid()) {
            throw new DomainException('Invalid CSRF context');
        }
        AdminPage::submit($request->getPostList()->toArray());
        $result = 'SAVED';
    } catch (Throwable $error) {
        $result = 'REFUSED';
    }
}
$GLOBALS['APPLICATION']->SetTitle('EventHub');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
if ($available) {
    echo '<style>' . file_get_contents(__DIR__ . '/../local/modules/eventhub.content/admin.css') . '</style>';
    if ($result !== null) {
        AdminPage::message($result);
    }
    AdminPage::render($request->getQueryList()->toArray());
} else {
    echo '<p>EventHub unavailable</p>';
}
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
