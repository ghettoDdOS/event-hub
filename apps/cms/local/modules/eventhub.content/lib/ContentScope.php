<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Iblock\IblockTable;
use Bitrix\Main\Loader;

final class ContentScope
{
    public static function kind(int $iblockId): ?string
    {
        if ($iblockId <= 0 || !Loader::includeModule('iblock')) {
            return null;
        }
        $row = IblockTable::getRow(['select' => ['CODE', 'IBLOCK_TYPE_ID'], 'filter' => ['=ID' => $iblockId]]);
        if ($row === null || $row['IBLOCK_TYPE_ID'] !== 'eventhub'
            || !in_array($row['CODE'], ['cities', 'topics', 'venues', 'speakers', 'events'], true)) {
            return null;
        }

        return $row['CODE'];
    }
}
