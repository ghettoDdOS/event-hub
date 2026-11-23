<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;

final class ContentPublication
{
    /** @var array<string, true> */
    private static array $pending = [];

    /** @param array<string, mixed> $fields */
    public static function beforeAdd(array &$fields): bool
    {
        if (ContentScope::kind((int) ($fields['IBLOCK_ID'] ?? 0)) === 'events' && ($fields['ACTIVE'] ?? 'Y') === 'Y') {
            // Native Add has no element ID yet. Stage inactive, then publish through guarded Update.
            self::$pending[$fields['XML_ID']] = true;
            $fields['ACTIVE'] = 'N';
        }

        return true;
    }

    /** @param array<string, mixed> $fields */
    public static function afterAdd(array &$fields): void
    {
        $uuid = (string) ($fields['XML_ID'] ?? '');
        if (!isset(self::$pending[$uuid])) {
            return;
        }
        unset(self::$pending[$uuid]);
        if (!empty($fields['RESULT']) && !(new \CIBlockElement())->Update((int) $fields['ID'], ['ACTIVE' => 'Y'])) {
            $fields['RESULT'] = false;
        }
    }

    /** @param array<string, mixed> $fields */
    public static function beforeUpdate(array &$fields): bool
    {
        $row = ContentState::load((int) ($fields['ID'] ?? 0));
        if ($row !== null && ContentScope::kind((int) $row['IBLOCK_ID']) === 'events' && ($fields['ACTIVE'] ?? $row['ACTIVE']) === 'Y') {
            $id = (int) $row['ID'];
            $block = (int) $row['IBLOCK_ID'];
            $db = Application::getConnection();
            if (!$db instanceof MysqliConnection) {
                throw new \DomainException('Cannot verify publication storage');
            }
            $uuid = $db->getSqlHelper()->forSql($row['XML_ID']);
            // Marker precedes visibility; failures may retain protection, never expose an unprotected event.
            $db->queryExecute("INSERT INTO b_eventhub_content_protection (ELEMENT_ID, IBLOCK_ID, EVENT_UUID, PROTECTED_AT) VALUES ($id, $block, '$uuid', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE ELEMENT_ID=ELEMENT_ID");
        }

        return true;
    }
}
