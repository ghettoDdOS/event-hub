<?php

declare(strict_types=1);

use EventHub\Content\ServiceApi;

if (is_file(__DIR__ . '/../../local/modules/eventhub.content/lib/ServiceApi.php')) {
    require_once __DIR__ . '/../../local/modules/eventhub.content/lib/ServiceProblem.php';
    require_once __DIR__ . '/../../local/modules/eventhub.content/lib/ServiceApi.php';
}

it('requires the receiver specific service credential before dispatch and never trusts browser cookies', function (): void {
    $key = bin2hex(random_bytes(32));
    $other = bin2hex(random_bytes(32));
    $settings = ['current' => $key, 'previous' => '', 'directory' => $other];
    $calls = 0;
    $dispatch = static function () use (&$calls): array {
        ++$calls;
        return ['ok' => true];
    };
    foreach ([
        [], ['HTTP_COOKIE' => 'EVENTHUB_CMS_SID=' . bin2hex(random_bytes(16))],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $other],
        ['HTTP_AUTHORIZATION' => 'bearer ' . $key . ' trailing'],
    ] as $headers) {
        $response = ServiceApi::handle($headers + ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/internal/content/v1/snapshots', 'CONTENT_TYPE' => 'application/json'], '{}', $settings, $dispatch);
        expect($response['status'])->toBe(401)
            ->and(json_decode($response['body'], true)['code'])->toBe('SERVICE_AUTH_REQUIRED')
            ->and($response['headers']['Cache-Control'])->toBe('no-store')
            ->and($response['headers']['WWW-Authenticate'] ?? null)->toBe('Bearer')
            ->and($response['headers'])->not->toHaveKey('Access-Control-Allow-Origin')
            ->and(str_contains($response['body'], $key) || str_contains($response['body'], $other))->toBeFalse();
    }
    expect($calls)->toBe(0);
});

it('rotates keys without granting access to the reverse direction or echoing an untrusted request id', function (): void {
    $old = bin2hex(random_bytes(32));
    $key = bin2hex(random_bytes(32));
    $directory = bin2hex(random_bytes(32));
    $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/internal/content/v1/snapshots', 'CONTENT_TYPE' => 'application/json'];
    foreach ([$old, $key] as $accepted) {
        $response = ServiceApi::handle($server + ['HTTP_AUTHORIZATION' => 'Bearer ' . $accepted, 'HTTP_X_REQUEST_ID' => "unsafe\r\nid"], '{}', ['current' => $key, 'previous' => $old, 'directory' => $directory], static fn() => ['ok' => true]);
        expect($response['status'])->toBe(200)
            ->and($response['headers']['X-Request-ID'])->toMatch('/^[A-Za-z0-9._-]{1,128}$/D');
    }
    $retired = ServiceApi::handle($server + ['HTTP_AUTHORIZATION' => 'Bearer ' . $old], '{}', ['current' => $key, 'previous' => '', 'directory' => $directory], static fn() => []);
    $shared = ServiceApi::handle($server + ['HTTP_AUTHORIZATION' => 'Bearer ' . $key], '{}', ['current' => $key, 'previous' => '', 'directory' => $key], static fn() => []);
    expect($retired['status'])->toBe(401)->and($shared['status'])->toBe(503);
});

it('validates the complete service request before reaching the content dispatcher', function (string $method, string $uri, string $body, string $type, array $headers, int $status, string $code): void {
    $key = bin2hex(random_bytes(32));
    $response = ServiceApi::handle([
        'REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'CONTENT_TYPE' => $type,
        'HTTP_AUTHORIZATION' => 'Bearer ' . $key,
    ] + $headers, $body, ['current' => $key, 'previous' => '', 'directory' => ''], static function (): never {
        throw new LogicException('Invalid request was dispatched');
    });
    expect($response['status'])->toBe($status)
        ->and(json_decode($response['body'], true)['code'])->toBe($code);
})->with([
    'version' => ['POST', '/internal/content/v2/snapshots', '{}', 'application/json', [], 404, 'UNSUPPORTED_API_VERSION'],
    'method' => ['GET', '/internal/content/v1/snapshots', '', '', [], 400, 'INVALID_REQUEST'],
    'query' => ['POST', '/internal/content/v1/snapshots?x=1', '{}', 'application/json', [], 400, 'INVALID_REQUEST'],
    'array not object' => ['POST', '/internal/content/v1/snapshots', '[]', 'application/json', [], 400, 'INVALID_REQUEST'],
    'unknown field' => ['POST', '/internal/content/v1/snapshots', '{"size":1}', 'application/json', [], 400, 'INVALID_REQUEST'],
    'oversize page' => ['POST', '/internal/content/v1/snapshots', '{"pageSize":101}', 'application/json', [], 400, 'INVALID_REQUEST'],
    'float page' => ['POST', '/internal/content/v1/snapshots', '{"pageSize":1.0}', 'application/json', [], 400, 'INVALID_REQUEST'],
    'invalid JSON' => ['POST', '/internal/content/v1/snapshots', '{', 'application/json', [], 400, 'INVALID_REQUEST'],
    'body bytes' => ['POST', '/internal/content/v1/snapshots', str_repeat(' ', 1025), 'application/json', [], 413, 'REQUEST_TOO_LARGE'],
    'content length' => ['POST', '/internal/content/v1/snapshots', '{}', 'application/json', ['CONTENT_LENGTH' => '1025'], 413, 'REQUEST_TOO_LARGE'],
    'content type' => ['POST', '/internal/content/v1/snapshots', '{}', 'text/plain', [], 415, 'UNSUPPORTED_MEDIA_TYPE'],
    'missing page token' => ['GET', '/internal/content/v1/snapshots/12345678-1234-4123-8123-123456789abc/pages/0', '', '', [], 400, 'INVALID_REQUEST'],
    'too many pages' => ['GET', '/internal/content/v1/snapshots/12345678-1234-4123-8123-123456789abc/pages/4096', '', '', ['HTTP_X_SNAPSHOT_TOKEN' => str_repeat('x', 32)], 400, 'INVALID_REQUEST'],
    'invalid UUID' => ['GET', '/internal/content/v1/events/unknown/organizers', '', '', [], 400, 'INVALID_REQUEST'],
]);

it('dispatches parsed values and hides exceptions behind a fixed problem response', function (): void {
    $key = bin2hex(random_bytes(32));
    $settings = ['current' => $key, 'previous' => '', 'directory' => ''];
    $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/internal/content/v1/snapshots', 'CONTENT_TYPE' => 'application/json; charset=utf-8', 'HTTP_AUTHORIZATION' => 'Bearer ' . $key, 'HTTP_X_REQUEST_ID' => 'safe-id'];
    $response = ServiceApi::handle($server, '{}', $settings, static fn(string $operation, array $arguments) => ['operation' => $operation, 'size' => $arguments['pageSize']]);
    expect(json_decode($response['body'], true))->toBe(['operation' => 'snapshot', 'size' => 50])
        ->and($response['headers']['X-Request-ID'])->toBe('safe-id');
    $response = ServiceApi::handle($server, '{}', $settings, static function () use ($key): never {
        throw new RuntimeException('Sensitive upstream ' . $key);
    });
    expect($response['status'])->toBe(503)
        ->and(json_decode($response['body'], true)['code'])->toBe('CONTENT_NOT_READY')
        ->and(str_contains($response['body'], $key))->toBeFalse();
});

it('rejects missing service authentication even before keys are configured and accepts contract UUID syntax', function (): void {
    $key = bin2hex(random_bytes(32));
    $uri = '/internal/content/v1/events/12345678-1234-7123-8123-123456789abc/organizers';
    $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri];
    expect(ServiceApi::handle($server, '', ['current' => '', 'previous' => '', 'directory' => ''], static fn() => [])['status'])->toBe(401);
    $response = ServiceApi::handle($server + ['HTTP_AUTHORIZATION' => 'Bearer ' . $key], '', ['current' => $key, 'previous' => '', 'directory' => ''], static fn(string $operation) => ['operation' => $operation]);
    expect($response['status'])->toBe(200)
        ->and(json_decode($response['body'], true))->toBe(['operation' => 'assignments']);
});

it('records only the authenticated assignment id and status without request or exception data', function (): void {
    $key = bin2hex(random_bytes(32));
    $requestId = '0123456789abcdef0123456789abcdef';
    $settings = ['current' => $key, 'previous' => '', 'directory' => ''];
    $server = [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/internal/content/v1/events/12345678-1234-4123-8123-123456789abc/organizers',
        'HTTP_X_REQUEST_ID' => $requestId,
        'HTTP_COOKIE' => 'EVENTHUB_CMS_SID=private-cookie',
    ];
    $authenticated = $server + ['HTTP_AUTHORIZATION' => 'Bearer ' . $key];
    $records = [];
    $record = static function (array $context) use (&$records): void {
        $records[] = $context;
    };
    $ok = ServiceApi::handle($authenticated, '', $settings, static fn() => ['organizerIds' => ['private-organizer']], $record);
    $fail = ServiceApi::handle($authenticated, '', $settings, static function (): never {
        throw new RuntimeException('private-exception');
    }, $record);
    $denied = ServiceApi::handle($server, '', $settings, static fn() => [], $record);
    $invalid = ServiceApi::handle(array_replace($authenticated, [
        'REQUEST_URI' => $server['REQUEST_URI'] . '?private-query',
    ]), '', $settings, static fn() => [], $record);
    $noCorrelation = ServiceApi::handle(array_replace($authenticated, [
        'HTTP_X_REQUEST_ID' => 'browser-provided-id',
    ]), '', $settings, static fn() => [], $record);

    expect($ok['headers']['X-Request-ID'])->toBe($requestId)
        ->and($fail['status'])->toBe(503)
        ->and($denied['status'])->toBe(401)
        ->and($invalid['status'])->toBe(400)
        ->and($noCorrelation['status'])->toBe(200)
        ->and($records)->toBe([
            ['requestId' => $requestId, 'status' => 200],
            ['requestId' => $requestId, 'status' => 503],
        ]);
});
