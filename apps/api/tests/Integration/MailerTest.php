<?php

declare(strict_types=1);

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

it('delivers through the SMTP proxy into Mailpit and reports a controlled outage', function (): void {
    expect(getenv('API_TEST_INFRASTRUCTURE'))->toBe('1');
    self::bootKernel();
    $http = HttpClient::create(['timeout' => 3, 'max_duration' => 5]);
    $transport = self::getContainer()->get(TransportInterface::class);
    $marker = 'api-smoke-'.bin2hex(random_bytes(12));
    $body = 'private-body-'.bin2hex(random_bytes(12));
    $email = (new Email())->from('runtime@example.test')->to('smoke@example.test')->subject($marker)->text($body);
    $sent = $transport->send($email);
    expect($sent)->not->toBeNull();
    $messages = $http->request('GET', 'http://mailpit:8025/api/v1/messages')->toArray();
    expect(array_column($messages['messages'], 'Subject'))->toContain($marker);
    unset($transport);
    self::ensureKernelShutdown();
    try {
        $http->request('POST', 'http://toxiproxy:8474/proxies/smtp', ['json' => ['enabled' => false]])->getContent();
        self::bootKernel();
        $transport = self::getContainer()->get(TransportInterface::class);
        try {
            $transport->send($email);
            self::fail('SMTP outage must fail delivery.');
        } catch (TransportExceptionInterface $failure) {
            expect($failure)->toBeInstanceOf(TransportExceptionInterface::class);
        }
    } finally {
        $http->request('POST', 'http://toxiproxy:8474/proxies/smtp', ['json' => ['enabled' => true]])->getContent();
    }
    $records = self::getContainer()->get('monolog.handler.test_capture')->getRecords();
    expect(json_encode($records, JSON_THROW_ON_ERROR))->not->toContain($body, 'runtime@example.test', 'smoke@example.test');
});
