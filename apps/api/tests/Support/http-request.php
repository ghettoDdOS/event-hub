<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

$http = Symfony\Component\HttpClient\HttpClient::create(['timeout' => 8, 'max_duration' => 10]);
$response = $http->request('POST', (string) getenv('PROBE_URL'), ['headers' => [
    'Cookie' => (string) getenv('PROBE_COOKIE'),
    'Origin' => 'https://eventhub.example.test',
    'X-CSRF-Token' => (string) getenv('PROBE_TOKEN'),
]]);
if (200 !== $response->getStatusCode()) {
    fwrite(STDERR, 'Unexpected HTTP status: '.$response->getStatusCode()."\n");
    fwrite(STDERR, $response->getContent(false)."\n");
    exit(1);
}
$response->getContent();
echo "completed\n";
