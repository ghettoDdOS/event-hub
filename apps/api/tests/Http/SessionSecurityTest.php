<?php

declare(strict_types=1);

it('issues a no-store CSRF context and a narrowly scoped secure cookie', function (): void {
    $client = self::createClient();
    $client->request('GET', 'https://api.eventhub.example.test/api/csrf', server: ['HTTP_ORIGIN' => 'https://eventhub.example.test']);
    $response = $client->getResponse();
    expect($response->getStatusCode())->toBe(200);
    expect(json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'])->not->toBeEmpty();
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe('https://eventhub.example.test');
    expect($response->headers->get('Access-Control-Allow-Credentials'))->toBe('true');
    expect($response->getVary())->toContain('Origin');
    $cookies = $response->headers->getCookies();
    expect($cookies)->toHaveCount(1);
    $cookie = $cookies[0];
    expect($cookie->getName())->toBe('eventhub_session');
    expect($cookie->getDomain())->toBe('eventhub.example.test');
    expect($cookie->getPath())->toBe('/');
    expect($cookie->isSecure())->toBeTrue();
    expect($cookie->isHttpOnly())->toBeTrue();
    expect($cookie->getSameSite())->toBe('lax');
    expect($client->getCookieJar()->allValues('https://cms.example.test/'))->toBe([]);
    expect($client->getCookieJar()->allValues('https://eventhub.example.test/'))->toHaveKey('eventhub_session');
});

it('answers trusted preflight without a session and exposes only safe correlation headers', function (): void {
    $client = self::createClient();
    $client->request('OPTIONS', 'https://api.eventhub.example.test/api/csrf', server: [
        'HTTP_ORIGIN' => 'https://eventhub.example.test',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'X-Request-ID',
    ]);
    $response = $client->getResponse();
    expect($response->isSuccessful())->toBeTrue();
    expect($response->headers->getCookies())->toBe([]);
    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe('https://eventhub.example.test');
    expect($response->headers->get('Access-Control-Allow-Credentials'))->toBe('true');
    expect($response->getVary())->toContain('Origin');
});

it('allows an idempotent browser command preflight without opening a session', function (string $header): void {
    $client = self::createClient();
    $client->request('OPTIONS', 'https://api.eventhub.example.test/api/orders/00000000-0000-0000-0000-000000000001/cancellations', server: [
        'HTTP_ORIGIN' => 'https://eventhub.example.test',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'Content-Type, X-CSRF-Token, X-Request-ID, Cancellation-Preview, '.$header,
    ]);
    $response = $client->getResponse();
    expect($response->getStatusCode())->toBe(200);
    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe('https://eventhub.example.test');
    expect($response->headers->get('Access-Control-Allow-Credentials'))->toBe('true');
    $allowed = array_map('trim', explode(',', strtolower($response->headers->get('Access-Control-Allow-Headers', ''))));
    sort($allowed);
    expect($allowed)->toBe(['cancellation-preview', 'content-type', 'idempotency-key', 'x-csrf-token', 'x-request-id']);
    expect($response->headers->getCookies())->toBe([]);
    expect($response->getVary())->toContain('Origin');
})->with(['Idempotency-Key', 'idempotency-key', 'IDEMPOTENCY-KEY']);

it('does not allow arbitrary headers alongside an idempotency key', function (): void {
    $client = self::createClient();
    $client->request('OPTIONS', 'https://api.eventhub.example.test/_test/session', server: [
        'HTTP_ORIGIN' => 'https://eventhub.example.test',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'Idempotency-Key, X-Private-Service-Key',
    ]);
    expect($client->getResponse()->getStatusCode())->toBe(400);
    expect(strtolower($client->getResponse()->headers->get('Access-Control-Allow-Headers', '')))->not->toContain('x-private-service-key', '*');
    expect($client->getResponse()->headers->getCookies())->toBe([]);
});

it('never grants CORS to an untrusted origin', function (string $origin): void {
    $client = self::createClient();
    $client->request('OPTIONS', 'https://api.eventhub.example.test/api/csrf', server: [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'X-CSRF-Token, Idempotency-Key',
    ]);
    expect($client->getResponse()->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
    expect($client->getResponse()->headers->getCookies())->toBe([]);
})->with(['https://cms.example.test', 'https://evil.example.test', 'https://eventhub.example.test.evil.test', 'null']);

it('requires trusted Origin and the current session token before mutation', function (): void {
    $client = self::createClient();
    $base = 'https://api.eventhub.example.test';
    $client->request('GET', $base.'/api/csrf');
    $token = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
    foreach ([
        ['HTTP_ORIGIN' => 'https://eventhub.example.test'],
        ['HTTP_ORIGIN' => 'https://cms.example.test', 'HTTP_X_CSRF_TOKEN' => $token],
        ['HTTP_X_CSRF_TOKEN' => $token],
        ['HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => 'foreign-token'],
    ] as $headers) {
        $client->request('POST', $base.'/_test/session', server: [...$headers, 'HTTP_IDEMPOTENCY_KEY' => 'command.security-1']);
        expect($client->getResponse()->getStatusCode())->toBe(403);
    }
    $client->request('GET', $base.'/_test/session');
    expect(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe(['value' => 0]);
    $client->request('POST', $base.'/_test/session', server: [
        'HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $token,
        'HTTP_IDEMPOTENCY_KEY' => 'command.security-1',
    ]);
    expect($client->getResponse()->getStatusCode())->toBe(200);
    expect(strtolower($client->getResponse()->headers->get('Access-Control-Expose-Headers', '')))->toBe('x-request-id');
    $client->request('GET', $base.'/_test/session');
    expect(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe(['value' => 1]);
    $logs = json_encode(self::getContainer()->get('monolog.handler.test_capture')->getRecords(), JSON_THROW_ON_ERROR);
    expect($logs)->not->toContain($token);
});

it('rejects the token from another session without changing its context', function (): void {
    $base = 'https://api.eventhub.example.test';
    $first = self::createClient();
    $first->request('GET', $base.'/api/csrf');
    $firstToken = json_decode($first->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['token'];
    $firstCookie = $first->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test')->getValue();
    self::ensureKernelShutdown();
    $second = self::createClient();
    $second->request('GET', $base.'/api/csrf');
    expect($second->getCookieJar()->get('eventhub_session', '/', 'eventhub.example.test')->getValue())->not->toBe($firstCookie);
    $second->request('POST', $base.'/_test/session', server: [
        'HTTP_ORIGIN' => 'https://eventhub.example.test', 'HTTP_X_CSRF_TOKEN' => $firstToken,
    ]);
    expect($second->getResponse()->getStatusCode())->toBe(403);
    $second->request('GET', $base.'/_test/session');
    expect(json_decode($second->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe(['value' => 0]);
});
