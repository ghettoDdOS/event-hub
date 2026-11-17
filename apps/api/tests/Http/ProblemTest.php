<?php

declare(strict_types=1);

it('returns correlated safe Problem Details for HTTP and unexpected errors', function (string $path, int $status): void {
    $client = self::createClient();
    $client->request('GET', $path, server: [
        'HTTP_X_REQUEST_ID' => 'probe.problem-1',
        'HTTP_AUTHORIZATION' => 'Bearer auth-secret',
        'HTTP_COOKIE' => 'eventhub_session=cookie-secret',
        'HTTP_X_CSRF_TOKEN' => 'csrf-secret',
    ]);
    $response = $client->getResponse();
    expect($response->getStatusCode())->toBe($status);
    expect($response->headers->get('Content-Type'))->toStartWith('application/problem+json');
    $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($problem)->toMatchArray(['type' => 'about:blank', 'status' => $status, 'requestId' => 'probe.problem-1']);
    expect($problem['title'])->not->toBeEmpty();
    expect($problem['code'])->not->toBeEmpty();
    expect($response->headers->get('X-Request-ID'))->toBe('probe.problem-1');
    if (422 === $status) {
        expect($problem['errors']['_request'])->toBe(['This value should not be blank.']);
    }
    $logs = json_encode(self::getContainer()->get('monolog.handler.test_capture')->getRecords(), JSON_THROW_ON_ERROR);
    expect($logs)->toContain('probe.problem-1');
    foreach (['fixture-secret', 'fixture-token', 'auth-secret', 'cookie-secret', 'csrf-secret', 'SQLSTATE', '/app/src', 'stackTrace'] as $secret) {
        expect($response->getContent())->not->toContain($secret);
        expect($logs)->not->toContain($secret);
    }
})->with([
    'not found' => ['/missing?token=fixture-token', 404],
    'unexpected' => ['/_test/error', 500],
    'validation' => ['/_test/validation', 422],
]);

it('validates supplied request IDs even for successful session-free responses', function (string $id, bool $accepted): void {
    $client = self::createClient();
    $client->request('GET', '/health/live', server: ['HTTP_X_REQUEST_ID' => $id]);
    $returned = $client->getResponse()->headers->get('X-Request-ID');
    expect($returned)->toMatch('/^[A-Za-z0-9._-]{1,128}$/D');
    expect($returned === $id)->toBe($accepted);
})->with([
    'valid' => ['request_42.test-A', true],
    'empty' => ['', false],
    'unsafe' => ['secret:/not-an-id', false],
    'too long' => [str_repeat('a', 129), false],
]);
