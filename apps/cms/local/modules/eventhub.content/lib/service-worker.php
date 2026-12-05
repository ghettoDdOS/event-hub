<?php

declare(strict_types=1);

use Bitrix\Main\Loader;
use EventHub\Content\ContentSnapshot;
use EventHub\Content\CurrentAssignments;
use EventHub\Content\ServiceProblem;
use EventHub\Content\OrganizerDirectorySource;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$level = ob_get_level();
ob_start();
try {
    $task = json_decode((string) file_get_contents('php://stdin', length: 65536), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($task) || !is_array($task['arguments'] ?? null) || !in_array($task['operation'] ?? '', ['snapshot', 'page', 'assignments', 'organizerEvents', 'directory'], true)) {
        throw new RuntimeException('Invalid content service operation');
    }
    define('NO_KEEP_STATISTIC', true);
    define('NO_AGENT_CHECK', true);
    define('NOT_CHECK_PERMISSIONS', true);
    define('NO_USER_AUTH', true);
    $_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
    $_SERVER['HTTP_HOST'] = (string) getenv('CMS_HOST');
    $_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'];
    $_SERVER['REQUEST_URI'] = '/internal/content/v1/service-worker';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    require '/var/www/html/bitrix/modules/main/include/prolog_before.php';
    if (!Loader::includeModule('eventhub.content') || !Loader::includeModule('iblock')) {
        throw new RuntimeException('Content service is not ready');
    }
    $arguments = $task['arguments'];
    $result = ['result' => match ($task['operation']) {
        'snapshot' => ContentSnapshot::create($arguments['pageSize']),
        'page' => ContentSnapshot::page($arguments['snapshotId'], $arguments['token'], $arguments['page']),
        'assignments' => CurrentAssignments::read($arguments['eventId']),
        'organizerEvents' => CurrentAssignments::events($arguments['organizerId'], $arguments['pageSize'], $arguments['afterEventId']),
        'directory' => OrganizerDirectorySource::read($arguments),
    }];
} catch (Throwable $error) {
    $result = ['status' => $error instanceof ServiceProblem ? $error->status : 503,
        'code' => $error instanceof ServiceProblem ? $error->problemCode : 'CONTENT_NOT_READY'];
}
while (ob_get_level() > $level) {
    ob_end_clean();
}
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
