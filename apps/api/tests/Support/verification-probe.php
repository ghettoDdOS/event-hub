<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new App\Kernel('test', true);
$kernel->boot();
$client = new KernelBrowser($kernel);
$client->disableReboot();
$base = 'https://api.eventhub.example.test';
$client->request('GET', $base.'/api/csrf');
$token = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
$db = $client->getContainer()->get(Connection::class);
fwrite(STDOUT, json_encode(['pid' => $db->fetchOne('SELECT pg_backend_pid()')], JSON_THROW_ON_ERROR)."\n");
fflush(STDOUT);
$client->request('POST', $base.'/api/identity/'.($argv[1] ?? 'email-verifications'), server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ORIGIN' => 'https://eventhub.example.test',
    'HTTP_X_CSRF_TOKEN' => $token,
], content: trim((string) fgets(STDIN)));
$response = $client->getResponse();
$code = 204 === $response->getStatusCode() ? null : json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'];
fwrite(STDOUT, json_encode([$response->getStatusCode(), $code], JSON_THROW_ON_ERROR)."\n");
$kernel->shutdown();
