<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Iblock\ElementTable;
use Bitrix\Iblock\PropertyEnumerationTable;

final class ContentState
{
    /** @return array<string, mixed>|null */
    public static function load(int $id): ?array
    {
        $row = ElementTable::getRow(['select' => ['ID', 'IBLOCK_ID', 'XML_ID', 'NAME', 'ACTIVE', 'ACTIVE_FROM', 'ACTIVE_TO', 'DETAIL_PICTURE', 'PREVIEW_PICTURE'], 'filter' => ['=ID' => $id]]);
        if ($row === null || ContentScope::kind((int) $row['IBLOCK_ID']) === null) {
            return null;
        }
        $row['PROPERTIES'] = [];
        $rows = \CIBlockElement::GetProperty((int) $row['IBLOCK_ID'], $id, [], []);
        while ($property = $rows->Fetch()) {
            $code = $property['CODE'];
            if ($property['MULTIPLE'] === 'Y') {
                $row['PROPERTIES'][$code] ??= [];
                if ($property['VALUE'] !== null && $property['VALUE'] !== false && $property['VALUE'] !== '') {
                    $row['PROPERTIES'][$code][] = $property['VALUE'];
                }
            } else {
                $row['PROPERTIES'][$code] = self::value($property['VALUE'], $property);
            }
        }

        return $row;
    }

    /** @param array<string, mixed> $row
     *  @param array<int|string, mixed> $values
     *  @return array<string, mixed>
     */
    public static function withProperties(array $row, array $values, bool $replace): array
    {
        foreach (ContentTime::definitions((int) $row['IBLOCK_ID']) as $code => $property) {
            $hasCode = array_key_exists($code, $values);
            $hasId = array_key_exists((int) $property['ID'], $values);
            if ($hasCode && $hasId) {
                throw new \DomainException($code);
            }
            if ($hasCode || $hasId) {
                $row['PROPERTIES'][$code] = self::value($values[$hasCode ? $code : (int) $property['ID']], $property);
            } elseif ($replace) {
                $row['PROPERTIES'][$code] = $property['MULTIPLE'] === 'Y' ? [] : '';
            }
        }

        return $row;
    }

    /** @param array<string, mixed> $property */
    private static function value(mixed $value, array $property): mixed
    {
        if ($property['MULTIPLE'] === 'Y') {
            if ($value === null || $value === false || $value === '') {
                return [];
            }
            if (!is_array($value) || array_key_exists('VALUE', $value)) {
                $value = [$value];
            }
            $result = [];
            foreach ($value as $item) {
                $item = ContentTime::single($item);
                if ($item !== '') {
                    $result[] = $item;
                }
            }

            return $result;
        }
        if ($property['USER_TYPE'] === 'HTML') {
            while (is_array($value) && !array_key_exists('TEXT', $value)) {
                if (array_key_exists('VALUE', $value) && array_diff(array_keys($value), ['VALUE', 'DESCRIPTION']) === []) {
                    $value = $value['VALUE'];
                } elseif (count($value) === 1) {
                    $value = reset($value);
                } elseif ($value === []) {
                    $value = '';
                } else {
                    throw new \DomainException($property['CODE']);
                }
            }
            if (is_string($value) && $value !== '') {
                $value = \CIBlockPropertyHTML::ConvertFromDB([], ['VALUE' => $value])['VALUE'];
            }
            if (is_array($value)) {
                if (array_diff(array_keys($value), ['TEXT', 'TYPE']) !== [] || !is_string($value['TEXT'] ?? null)) {
                    throw new \DomainException($property['CODE']);
                }

                return $value['TEXT'];
            }

            return $value === null || $value === false ? '' : $value;
        }

        $value = ContentTime::single($value);
        if ($property['PROPERTY_TYPE'] === 'L' && $property['CODE'] === 'ARCHIVED') {
            if ($value === '') {
                return 'N';
            }
            if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value)) {
                throw new \DomainException('ARCHIVED');
            }
            $enum = PropertyEnumerationTable::getByPrimary(['ID' => (int) $value, 'PROPERTY_ID' => (int) $property['ID']])->fetch();
            if (!$enum || (int) $enum['PROPERTY_ID'] !== (int) $property['ID']
                || !in_array($enum['XML_ID'], ['N', 'Y'], true)) {
                throw new \DomainException('ARCHIVED');
            }

            return $enum['XML_ID'];
        }

        return $value;
    }
}
