<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class ServiceWorkerGuard
{
    public static function delay(): void
    {
        if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/internal/content/')) {
            usleep(3000000);
        }
    }

    public static function noise(): void
    {
        if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/internal/content/')) {
            $message = 'SENSITIVE_SERVICE_OUTPUT' . getenv('CMS_CONTENT_READ_KEY');
            fwrite(STDOUT, $message);
            fwrite(STDERR, $message);
            throw new \RuntimeException($message);
        }
    }

    public static function overflow(): void
    {
        if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/internal/content/')) {
            fwrite(STDOUT, str_repeat('x', 13 * 1024 * 1024));
        }
    }
}
