<?php

declare(strict_types=1);

$autoload = '/app/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

if (PHP_SAPI !== 'cli' && \Bitrix\Main\Loader::includeModule('eventhub.content')) {
    try {
        \EventHub\Content\ContentMutation::beforeRequest();
    } catch (\Throwable $error) {
        http_response_code(503);
        exit('Content operation unavailable; retry the complete request.');
    }
}
