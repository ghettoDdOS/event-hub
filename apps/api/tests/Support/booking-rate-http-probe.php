<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;

require dirname(__DIR__).'/bootstrap.php';

$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$kernel = new App\Kernel('test', true);
$kernel->boot();
$browser = new KernelBrowser($kernel);
$browser->disableReboot();
$browser->getCookieJar()->set(new Cookie('eventhub_session', $payload['session'], path: '/', domain: 'eventhub.example.test', secure: true));
$db = $browser->getContainer()->get(Connection::class);
$pid = $db->fetchOne('SELECT pg_backend_pid()');
$browser->request('POST', 'https://api.eventhub.example.test/api/orders', server: [
    'REMOTE_ADDR' => '192.0.2.100',
    'HTTP_X_FORWARDED_FOR' => $payload['forwarded'],
    'HTTP_ORIGIN' => 'https://eventhub.example.test',
    'HTTP_X_CSRF_TOKEN' => $payload['csrf'],
    'HTTP_IDEMPOTENCY_KEY' => $payload['key'],
    'CONTENT_TYPE' => 'application/json',
], content: $payload['body']);
$response = $browser->getResponse();
fwrite(STDOUT, json_encode([
    'pid' => $pid,
    'status' => $response->getStatusCode(),
    'retryAfter' => $response->headers->get('Retry-After'),
    'body' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
], JSON_THROW_ON_ERROR)."\n");
$kernel->shutdown();
