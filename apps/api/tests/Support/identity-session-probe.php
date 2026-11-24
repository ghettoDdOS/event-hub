<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new App\Kernel('test', true);
$kernel->boot();
$client = new KernelBrowser($kernel);
$client->disableReboot();
$db = $client->getContainer()->get(Connection::class);
fwrite(STDOUT, json_encode(['pid' => $db->fetchOne('SELECT pg_backend_pid()')], JSON_THROW_ON_ERROR)."\n");
fflush(STDOUT);
$data = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
$client->getCookieJar()->set(new Cookie('eventhub_session', $data['session'], path: '/', domain: 'eventhub.example.test', secure: true));
$client->request($data['method'], 'https://api.eventhub.example.test/api/identity/'.($data['path'] ?? 'session'), server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ORIGIN' => 'https://eventhub.example.test',
    'HTTP_X_CSRF_TOKEN' => $data['csrf'],
], content: isset($data['fields']) ? json_encode($data['fields'], JSON_THROW_ON_ERROR) : '');
fwrite(STDOUT, json_encode($client->getResponse()->getStatusCode(), JSON_THROW_ON_ERROR)."\n");
$kernel->shutdown();
