<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class IblockHttpGuard
{
    public static function update(int $protectedId, array $fields): bool
    {
        if ((int) $fields['ID'] !== $protectedId) {
            return true;
        }
        $GLOBALS['APPLICATION']->ThrowException('Compatibility HTTP update denied');

        return false;
    }

    public static function delete(int $protectedId, int $elementId): bool
    {
        if ($elementId !== $protectedId) {
            return true;
        }
        $GLOBALS['APPLICATION']->ThrowException('Compatibility HTTP delete denied');

        return false;
    }
}
