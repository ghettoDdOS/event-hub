<?php

declare(strict_types=1);

use App\Module\Notification\Service\ProofKeys;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new App\Kernel('test', true);
$kernel->boot();
$client = new KernelBrowser($kernel);
$client->disableReboot();
$container = $client->getContainer();
$container->set(ProofKeys::class, new ProofKeys('current', ['current' => base64_encode(str_repeat('k', 32))]));
$client->request('GET', 'https://api.eventhub.example.test/api/csrf');
$token = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
$db = $container->get(Connection::class);
fwrite(STDOUT, json_encode(['pid' => $db->fetchOne('SELECT pg_backend_pid()')], JSON_THROW_ON_ERROR)."\n");
fflush(STDOUT);
fgets(STDIN);
$client->request('POST', 'https://api.eventhub.example.test/api/identity/registrations', server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ORIGIN' => 'https://eventhub.example.test',
    'HTTP_X_CSRF_TOKEN' => $token,
], content: json_encode(['name' => 'Participant', 'email' => $argv[1], 'password' => 'example password', 'locale' => 'en'], JSON_THROW_ON_ERROR));
$response = $client->getResponse();
fwrite(STDOUT, json_encode([$response->getStatusCode(), $response->getContent()], JSON_THROW_ON_ERROR)."\n");
$kernel->shutdown();
