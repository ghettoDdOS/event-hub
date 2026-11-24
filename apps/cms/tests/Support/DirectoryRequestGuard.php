<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class DirectoryRequestGuard
{
    public static function configure(string $path): void
    {
        if (is_file($path) && str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/bitrix/admin/')) {
            foreach (json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR) as $name => $value) {
                putenv($name . '=' . $value);
            }
        }
    }
}
