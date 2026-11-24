<?php

declare(strict_types=1);

it('serves the real administrator login through nginx and FPM', function (): void {
    $context = stream_context_create(['http' => [
        'header' => 'Host: ' . getenv('CMS_HOST'),
        'ignore_errors' => true,
        'timeout' => 15,
    ]]);
    $body = file_get_contents('http://cms-web:8080/bitrix/admin/', false, $context);

    expect($http_response_header[0] ?? 'No HTTP response')->toContain('200')
        ->and(is_string($body) && str_contains($body, 'USER_LOGIN'))->toBeTrue();
});

it('emits a secure host-only native session cookie through nginx and FPM', function (): void {
    $context = stream_context_create(['http' => [
        'header' => 'Host: ' . getenv('CMS_HOST'),
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 15,
    ]]);
    $body = file_get_contents('http://cms-web:8080/bitrix/admin/', false, $context);
    $sessionCookies = array_values(array_filter(
        $http_response_header ?? [],
        static fn(string $header): bool => stripos($header, 'Set-Cookie: EVENTHUB_CMS_SID=') === 0,
    ));

    expect($http_response_header[0] ?? 'No HTTP response')->toContain('200')
        ->and(is_string($body) && str_contains($body, 'USER_LOGIN'))->toBeTrue()
        ->and(count($sessionCookies))->toBe(1);

    // Drop the session ID before assertions so failures cannot expose it.
    $attributes = array_map(
        static fn(string $attribute): string => strtolower(trim($attribute)),
        array_slice(explode(';', $sessionCookies[0]), 1),
    );
    expect($attributes)->toContain('secure', 'httponly', 'samesite=lax', 'path=/')
        ->and(array_filter(
            $attributes,
            static fn(string $attribute): bool => str_starts_with($attribute, 'domain='),
        ))->toBe([]);
});

it('routes unauthenticated content requests to a private JSON problem without creating a CMS browser session', function (): void {
    $context = stream_context_create(['http' => [
        'header' => 'Host: ' . getenv('CMS_HOST'),
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 3,
    ]]);
    $body = file_get_contents('http://cms-web:8080/internal/content/v1/snapshots', false, $context);
    expect($http_response_header[0] ?? 'No HTTP response')->toContain('401')
        ->and(json_decode($body, true)['code'])->toBe('SERVICE_AUTH_REQUIRED')
        ->and(count(array_filter($http_response_header, static fn(string $header): bool => stripos($header, 'Set-Cookie:') === 0)))->toBe(0)
        ->and(count(array_filter($http_response_header, static fn(string $header): bool => stripos($header, 'Cache-Control: no-store') === 0)))->toBe(1);
});
