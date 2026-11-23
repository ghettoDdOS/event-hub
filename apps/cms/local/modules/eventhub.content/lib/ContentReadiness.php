<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Iblock\IblockTable;
use Bitrix\Iblock\PropertyEnumerationTable;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;
use Bitrix\Main\GroupTable;
use Bitrix\Main\Loader;
use EventHub\Content\Storage\StorageReadiness;

final class ContentReadiness
{
    public static function isReady(): bool
    {
        try {
            return Loader::includeModule('iblock') && self::checkStructure();
        } catch (\Throwable) {
            return false;
        }
    }

    private static function checkStructure(): bool
    {
        $groups = [];
        foreach (GroupTable::getList(['filter' => ['@STRING_ID' => ['eventhub_content_marketer', 'eventhub_content_organizer']]]) as $group) {
            if ($group['ACTIVE'] !== 'Y' || $group['ANONYMOUS'] !== 'N' || (int) $group['ID'] <= 2 || isset($groups[$group['STRING_ID']])) {
                return false;
            }
            $groups[$group['STRING_ID']] = (int) $group['ID'];
        }
        if (count($groups) !== 2) {
            return false;
        }
        $blocks = [];
        foreach (IblockTable::getList(['filter' => ['=IBLOCK_TYPE_ID' => 'eventhub']]) as $block) {
            $code = $block['CODE'];
            if (!in_array($code, ['cities', 'topics', 'venues', 'speakers', 'events'], true)) {
                continue;
            }
            if (isset($blocks[$code]) || $block['ACTIVE'] !== 'Y' || (int) $block['VERSION'] !== 2
                || $block['RIGHTS_MODE'] !== 'S' || $block['INDEX_ELEMENT'] !== 'N'
                || $block['INDEX_SECTION'] !== 'N' || $block['WORKFLOW'] !== 'N' || $block['BIZPROC'] !== 'N') {
                return false;
            }
            $id = (int) $block['ID'];
            // There is no D7 read API for the native field defaults and simple-mode ACL.
            $permissions = \CIBlock::GetGroupPermissions($id);
            if (($permissions[1] ?? 'D') !== 'X' || ($permissions[$groups['eventhub_content_marketer']] ?? 'D') !== 'W') {
                return false;
            }
            foreach ($permissions as $groupId => $permission) {
                if (!in_array((int) $groupId, [1, $groups['eventhub_content_marketer']], true) && $permission !== 'D') {
                    return false;
                }
            }
            $fields = \CIBlock::GetFields($id);
            if (($fields['XML_ID']['IS_REQUIRED'] ?? '') !== 'Y'
                || ($code === 'events' && ($fields['ACTIVE']['DEFAULT_VALUE'] ?? '') !== 'N')
                || !empty($fields['ACTIVE_FROM']['DEFAULT_VALUE']) || !empty($fields['ACTIVE_TO']['DEFAULT_VALUE'])) {
                return false;
            }
            $blocks[$code] = $id;
        }
        if (count($blocks) !== 5) {
            return false;
        }
        $properties = [
            'cities' => ['NAME_EN' => ['S']],
            'topics' => ['NAME_EN' => ['S']],
            'venues' => [
                'NAME_EN' => ['S'], 'ADDRESS_RU' => ['S'], 'ADDRESS_EN' => ['S'],
                'CITY' => ['E', '', 'N', $blocks['cities']], 'TIMEZONE' => ['S'],
            ],
            'speakers' => [
                'NAME_EN' => ['S'], 'BIO_RU' => ['S', 'HTML'], 'BIO_EN' => ['S', 'HTML'],
                'POSITION_RU' => ['S'], 'POSITION_EN' => ['S'],
            ],
            'events' => [
                'NAME_EN' => ['S'], 'DESCRIPTION_RU' => ['S', 'HTML'], 'DESCRIPTION_EN' => ['S', 'HTML'],
                'PROGRAM_RU' => ['S', 'HTML'], 'PROGRAM_EN' => ['S', 'HTML'],
                'COVER_ALT_RU' => ['S'], 'COVER_ALT_EN' => ['S'],
                'VENUE' => ['E', '', 'N', $blocks['venues']],
                'SPEAKERS' => ['E', '', 'Y', $blocks['speakers']], 'TOPICS' => ['E', '', 'Y', $blocks['topics']],
                'STARTS_AT_UTC' => ['S'], 'REGISTRATION_OPENS_AT_UTC' => ['S'],
                'SEAT_CAPACITY' => ['N'], 'PRICE_KOPECKS' => ['S'], 'ORGANIZERS' => ['S', '', 'Y'], 'ARCHIVED' => ['L'],
            ],
        ];
        $tables = [
            'b_iblock', 'b_iblock_element', 'b_iblock_property', 'b_iblock_property_enum', 'b_file',
            'b_eventhub_content_protection', 'b_eventhub_content_snapshot',
            'b_eventhub_content_snapshot_item', 'b_eventhub_content_organizer_binding',
            'b_eventhub_content_revision', 'b_eventhub_content_snapshot_delivery', 'b_eventhub_content_snapshot_page',
        ];
        foreach ($blocks as $code => $id) {
            $found = [];
            foreach (PropertyTable::getList(['filter' => ['=IBLOCK_ID' => $id]]) as $property) {
                $propertyCode = $property['CODE'];
                if (!isset($properties[$code][$propertyCode])) {
                    continue;
                }
                [$type, $userType, $multiple, $target] = array_pad($properties[$code][$propertyCode], 4, null);
                if (isset($found[$propertyCode]) || $property['ACTIVE'] !== 'Y'
                    || $property['PROPERTY_TYPE'] !== $type || (string) $property['USER_TYPE'] !== ($userType ?? '')
                    || $property['MULTIPLE'] !== ($multiple ?? 'N') || (int) $property['LINK_IBLOCK_ID'] !== ($target ?? 0)) {
                    return false;
                }
                $found[$propertyCode] = true;
                if ($code === 'events' && $propertyCode === 'ARCHIVED') {
                    $values = [];
                    foreach (PropertyEnumerationTable::getList(['filter' => ['=PROPERTY_ID' => $property['ID']]]) as $value) {
                        $values[] = $value['XML_ID'] . ':' . $value['DEF'];
                    }
                    sort($values);
                    if ($values !== ['N:Y', 'Y:N']) {
                        return false;
                    }
                }
            }
            if (count($found) !== count($properties[$code])) {
                return false;
            }
            $tables[] = 'b_iblock_element_prop_s' . $id;
            $tables[] = 'b_iblock_element_prop_m' . $id;
        }
        $connection = Application::getConnection();
        if (!$connection instanceof MysqliConnection) {
            return false;
        }
        $quoted = array_map(static fn(string $table): string => "'" . $connection->getSqlHelper()->forSql($table) . "'", $tables);
        $count = 0;
        $rows = $connection->query('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(',', $quoted) . ')');
        while ($row = $rows->fetch()) {
            if ($row['ENGINE'] !== 'InnoDB') {
                return false;
            }
            $count++;
        }
        if ($count !== count($tables)) {
            return false;
        }
        return StorageReadiness::isReady($connection);
    }
}
