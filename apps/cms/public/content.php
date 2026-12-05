<?php

declare(strict_types=1);

use EventHub\Content\ServiceApi;
use EventHub\Content\ServiceProcess;

require_once __DIR__ . '/../local/modules/eventhub.content/lib/ServiceProblem.php';
require_once __DIR__ . '/../local/modules/eventhub.content/lib/ServiceApi.php';
require_once __DIR__ . '/../local/modules/eventhub.content/lib/ServiceProcess.php';

$buffer = ob_get_level();
ob_start();
$response = ServiceApi::handle($_SERVER, (string) file_get_contents('php://input', length: 1025), [
    'current' => (string) getenv('CMS_CONTENT_READ_KEY'),
    'previous' => (string) getenv('CMS_CONTENT_READ_PREVIOUS_KEY'),
    'directory' => (string) getenv('CMS_ORGANIZER_DIRECTORY_KEY'),
], ServiceProcess::request(...), static function (array $context): void {
    error_log(json_encode(['message' => 'cms_assignment_request'] + $context, JSON_THROW_ON_ERROR));
});
while (ob_get_level() > $buffer) {
    ob_end_clean();
}
header_remove('Set-Cookie');
http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
echo $response['body'];
