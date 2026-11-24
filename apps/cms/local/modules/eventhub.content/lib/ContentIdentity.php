<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Iblock\ElementTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UuidGenerator;

final class ContentIdentity
{
    /** @param array<string, mixed> $fields */
    public static function beforeAdd(array &$fields): bool
    {
        if (ContentScope::kind((int) ($fields['IBLOCK_ID'] ?? 0)) === null) {
            return true;
        }
        if (!self::hasCanonicalKeys($fields)) {
            return self::deny();
        }
        do {
            $uuid = UuidGenerator::generateV4();
        } while (ElementTable::getRow(['select' => ['ID'], 'filter' => ['=XML_ID' => $uuid]]) !== null);
        // Native copy and imports must never reuse their supplied source identity.
        $fields['XML_ID'] = $uuid;

        return true;
    }

    /** @param array<string, mixed> $fields */
    public static function beforeUpdate(array &$fields): bool
    {
        // Raw SQL can move an external element into our namespace before scoped validation.
        foreach (array_keys($fields) as $key) {
            if (strtoupper($key) === '~IBLOCK_ID') {
                return self::deny('EVENTHUB_CONTENT_RAW_IBLOCK_UPDATE_FORBIDDEN');
            }
        }
        $id = (int) ($fields['ID'] ?? 0);
        $row = ElementTable::getRow(['select' => ['IBLOCK_ID', 'XML_ID'], 'filter' => ['=ID' => $id]]);
        if ($row === null || ContentScope::kind((int) $row['IBLOCK_ID']) === null) {
            return true;
        }
        if (!self::hasCanonicalKeys($fields)
            || (array_key_exists('XML_ID', $fields) && $fields['XML_ID'] !== $row['XML_ID'])
            || (array_key_exists('IBLOCK_ID', $fields) && (int) $fields['IBLOCK_ID'] !== (int) $row['IBLOCK_ID'])) {
            return self::deny();
        }

        return true;
    }

    /** @param array<string, mixed> $fields */
    private static function hasCanonicalKeys(array $fields): bool
    {
        foreach (array_keys($fields) as $key) {
            $canonical = strtoupper(ltrim($key, '~'));
            if (in_array($canonical, ['XML_ID', 'IBLOCK_ID'], true) && $key !== $canonical) {
                return false;
            }
        }

        return true;
    }

    private static function deny(string $message = 'EVENTHUB_CONTENT_IDENTITY_IMMUTABLE'): bool
    {
        Loc::loadMessages(__FILE__);
        $GLOBALS['APPLICATION']->ThrowException(Loc::getMessage($message));

        return false;
    }
}
