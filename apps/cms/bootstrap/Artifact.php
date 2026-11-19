<?php

declare(strict_types=1);

namespace EventHub\Cms;

final class Artifact
{
    public const SHA256 = 'ac3e80ba2f02d00b9a14a5f74423832154f5517f9e72cca4818529fba1ad2f01';
    public const MAIN_VERSION = '26.150.0';

    public static function verify(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Start artifact is not readable');
        }
        if (!hash_equals(self::SHA256, hash_file('sha256', $path))) {
            throw new \RuntimeException('Start artifact SHA-256 mismatch');
        }
    }
}
