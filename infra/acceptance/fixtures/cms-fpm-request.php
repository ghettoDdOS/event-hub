<?php

declare(strict_types=1);

function request(array $params): string
{
    $stream = false;
    for ($i = 0; $i < 40 && !$stream; ++$i) {
        $stream = @stream_socket_client('tcp://127.0.0.1:9000', $errno, $error, 0.1);
        if (!$stream) {
            usleep(50_000);
        }
    }
    if (!$stream) {
        throw new RuntimeException('FPM did not start');
    }
    stream_set_timeout($stream, 3);

    $frame = static fn (int $type, string $body): string => pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0) . $body;
    $data = '';
    foreach ($params as $key => $value) {
        $data .= chr(strlen($key)) . chr(strlen($value)) . $key . $value;
    }
    fwrite($stream, $frame(1, pack('nCxxxxx', 1, 0)) . $frame(4, $data) . $frame(4, '') . $frame(5, ''));
    $response = stream_get_contents($stream);
    fclose($stream);

    return $response;
}

$id = '0123456789abcdef0123456789abcdef';
$path = '/internal/content/v1/events/12345678-1234-4123-8123-123456789abc/organizers';
$params = [
    'SCRIPT_FILENAME' => '/app/public/content.php',
    'SCRIPT_NAME' => $path,
    'DOCUMENT_URI' => $path,
    'REQUEST_URI' => $path,
    'REQUEST_METHOD' => 'GET',
    'HTTP_COOKIE' => 'EVENTHUB_CMS_SID=fixture-cookie-canary',
    'HTTP_X_REQUEST_ID' => $id,
];
$authenticated = $params + ['HTTP_AUTHORIZATION' => 'Bearer ' . getenv('CMS_CONTENT_READ_KEY')];
foreach ([
    [503, $authenticated],
    [401, $params],
    [400, array_replace($authenticated, [
        'REQUEST_URI' => $path . '?fixture-query-canary=1',
        'QUERY_STRING' => 'fixture-query-canary=1',
    ])],
] as [$status, $request]) {
    $response = request($request);
    if (!str_contains($response, "Status: $status ")
        || !str_contains($response, "X-Request-ID: $id")
        || str_contains($response, 'cms_assignment_request')) {
        throw new RuntimeException("Unexpected FastCGI response for expected status $status");
    }
}
