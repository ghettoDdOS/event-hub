<?php

declare(strict_types=1);

namespace App\Module\Identity;

final class AccountId
{
    public const string PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public static function isValid(string $value): bool
    {
        return 1 === preg_match('/\A'.self::PATTERN.'\z/', $value);
    }
}
