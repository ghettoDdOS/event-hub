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
