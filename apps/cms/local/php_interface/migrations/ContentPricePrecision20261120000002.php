<?php

declare(strict_types=1);

namespace Sprint\Migration;

use Bitrix\Main\Loader;
use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;
use EventHub\Content\ContentMutation;
use EventHub\Content\ContentLock;

final class ContentPricePrecision20261120000002 extends Version
{
    /** @var string */
    protected $description = 'Preserve integer kopecks without native numeric rounding';
    /** @var string */
    protected $moduleVersion = '5.16.1';

    public function up(): void
    {
        if (!Loader::includeModule('iblock') || !$GLOBALS['USER']->IsAdmin()) {
            throw new \RuntimeException('Content migrations require iblock and a CMS administrator');
        }
        if (!Loader::includeModule('eventhub.content')) {
            throw new \RuntimeException('Content protection must be installed before upgrading prices');
        }
        ContentMutation::acquire();
        ContentLock::requireIdle();
        $connection = Application::getConnection();
        if (!$connection instanceof MysqliConnection) {
            throw new \RuntimeException('Price migration requires the supported CMS database');
        }
        $blocks = \CIBlock::GetList([], ['TYPE' => 'eventhub', '=CODE' => 'events', 'CHECK_PERMISSIONS' => 'N']);
        $block = $blocks->Fetch();
        if (!$block || $blocks->Fetch() || (int) $block['VERSION'] !== 2) {
            throw new \RuntimeException('Price migration requires one separate-storage events block');
        }
        $properties = \CIBlockProperty::GetList([], ['IBLOCK_ID' => $block['ID'], 'CODE' => 'PRICE_KOPECKS']);
        $property = $properties->Fetch();
        if (!$property || $properties->Fetch() || $property['CODE'] !== 'PRICE_KOPECKS'
            || $property['MULTIPLE'] !== 'N' || (string) $property['USER_TYPE'] !== ''
            || !in_array($property['PROPERTY_TYPE'], ['N', 'S'], true)) {
            throw new \RuntimeException('Conflicting price metadata; preserve structure for diagnosis');
        }
        $column = 'PROPERTY_' . (int) $property['ID'];
        $table = 'b_iblock_element_prop_s' . (int) $block['ID'];
        $prices = [];
        $rows = $connection->query("SELECT IBLOCK_ELEMENT_ID, $column AS PRICE FROM $table WHERE $column IS NOT NULL");
        while ($row = $rows->fetch()) {
            $value = (string) $row['PRICE'];
            if ($value === '') {
                continue;
            }
            if (!preg_match('/^(0|[1-9][0-9]*)(?:\.0+)?$/D', $value, $match)
                || strlen($match[1]) > 16 || (strlen($match[1]) === 16 && strcmp($match[1], '9007199254740991') > 0)) {
                throw new \RuntimeException('Invalid historical price; preserve values for explicit correction');
            }
            $prices[(int) $row['IBLOCK_ELEMENT_ID']] = $match[1];
        }
        if ($property['PROPERTY_TYPE'] === 'N') {
            // Change only the property type; native numeric rounding must not touch the existing values.
            if (!(new \CIBlockProperty())->Update((int) $property['ID'], ['PROPERTY_TYPE' => 'S'])) {
                throw new \RuntimeException('Price storage upgrade failed; preserve data and retry');
            }
        }
        unset($GLOBALS['BX_IBLOCK_PROP_CACHE'][(int) $block['ID']]);
        $connection->clearCaches($table);
        foreach ($prices as $id => $value) {
            \CIBlockElement::SetPropertyValuesEx($id, (int) $block['ID'], ['PRICE_KOPECKS' => $value]);
            $stored = \CIBlockElement::GetProperty((int) $block['ID'], $id, [], ['CODE' => 'PRICE_KOPECKS'])->Fetch();
            if (!$stored || $stored['VALUE'] !== $value) {
                throw new \RuntimeException('Exact price verification failed; preserve data and retry');
            }
        }
    }

    public function down(): void
    {
        throw new \RuntimeException('Price rollback would lose precision; retain exact integer storage');
    }
}
