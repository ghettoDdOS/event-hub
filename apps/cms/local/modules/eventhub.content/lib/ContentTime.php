<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Iblock\ElementTable;
use Bitrix\Main\Localization\Loc;

final class ContentTime
{
    public const MOMENTS = ['STARTS_AT_UTC', 'REGISTRATION_OPENS_AT_UTC'];

    /** @param array<string, mixed> $fields */
    public static function beforeAdd(array &$fields): bool
    {
        return self::prepare($fields, (int) ($fields['IBLOCK_ID'] ?? 0), 0);
    }

    /** @param array<string, mixed> $fields */
    public static function beforeUpdate(array &$fields): bool
    {
        $id = (int) ($fields['ID'] ?? 0);
        $row = ElementTable::getRow(['select' => ['IBLOCK_ID'], 'filter' => ['=ID' => $id]]);

        return $row === null || self::prepare($fields, (int) $row['IBLOCK_ID'], $id);
    }

    /** @param array<string, mixed> $fields */
    private static function prepare(array &$fields, int $block, int $id): bool
    {
        $kind = ContentScope::kind($block);
        if (!in_array($kind, ['events', 'venues'], true) || !isset($fields['PROPERTY_VALUES'])) {
            return true;
        }
        try {
            $values = &$fields['PROPERTY_VALUES'];
            if (!is_array($values)) {
                throw new \DomainException('Invalid properties');
            }
            if ($values === []) {
                return true;
            }
            $properties = self::definitions($block);
            $venue = self::incoming($values, $properties['VENUE'] ?? [], null);
            $zone = null;
            foreach ($properties as $code => $property) {
                if ($code !== 'TIMEZONE' && !in_array($code, self::MOMENTS, true)) {
                    continue;
                }
                $incoming = self::incoming($values, $property, null);
                if ($kind === 'events' && $id > 0 && $incoming === null) {
                    // Native Update replaces the entire property set; omitted moments are not an explicit reschedule.
                    $values[$code] = self::stored($block, $id, $code);
                }
                foreach ([$code, (int) $property['ID']] as $key) {
                    if (!array_key_exists($key, $values)) {
                        continue;
                    }
                    $value = self::single($values[$key]);
                    if (is_array($value)) {
                        if ($code === 'TIMEZONE' || array_diff(array_keys($value), ['LOCAL', 'TIMEZONE', 'OFFSET', 'EDIT']) !== []
                            || count(array_filter($value, 'is_string')) !== count($value)
                            || !in_array($value['EDIT'] ?? '', ['Y', 'N'], true)) {
                            throw new \DomainException('Invalid local time control');
                        }
                        if ($value['EDIT'] === 'N') {
                            if ($id <= 0) {
                                throw new \DomainException('A new event requires an explicit moment');
                            }
                            $value = self::stored($block, $id, $code);
                        } elseif (($value['LOCAL'] ?? '') === '') {
                            $value = '';
                        } else {
                            if (!is_scalar($venue) || !ctype_digit((string) $venue) || (int) $venue <= 0) {
                                throw new \DomainException('Select a venue');
                            }
                            $zone ??= self::venueTimezone((int) $venue);
                            if (($value['TIMEZONE'] ?? '') !== $zone) {
                                throw new \DomainException('Select the current venue timezone');
                            }
                            $value = EventTime::fromLocal($value['LOCAL'], $zone, $value['OFFSET'] ?? null);
                        }
                    }
                    self::validate($code, $value);
                    $values[$key] = $value;
                }
            }
        } catch (\DomainException) {
            Loc::loadMessages(__FILE__);
            $GLOBALS['APPLICATION']->ThrowException(Loc::getMessage('EVENTHUB_CONTENT_INVALID_TIME'));

            return false;
        }

        return true;
    }

    /** @param array<int|string, mixed> $values */
    public static function propertyValuesEx(int $id, int $block, array $values): void
    {
        self::check($id, $block, $values);
    }

    /** @param array<int, array<string, mixed>> $selected */
    public static function propertyValues(int $id, int $block, mixed $values, int|string|false $code = false, array $selected = []): void
    {
        if ($code !== false) {
            foreach ($selected as $property) {
                self::check($id, $block, [(int) $property['ID'] => $values]);
            }
        } else {
            self::check($id, $block, $values);
        }
    }

    private static function check(int $id, int $block, mixed $values): void
    {
        $row = ElementTable::getRow(['select' => ['IBLOCK_ID'], 'filter' => ['=ID' => $id]]);
        $block = (int) ($row['IBLOCK_ID'] ?? $block);
        if (!in_array(ContentScope::kind($block), ['events', 'venues'], true)) {
            return;
        }
        if (!is_array($values)) {
            throw new \DomainException('Invalid properties');
        }
        foreach (self::definitions($block) as $code => $property) {
            if ($code === 'TIMEZONE' || in_array($code, self::MOMENTS, true)) {
                $value = self::incoming($values, $property, null);
                if ($value !== null) {
                    self::validate($code, $value);
                }
            }
        }
    }

    private static function validate(string $code, mixed $value): void
    {
        if (!is_string($value)) {
            throw new \DomainException('Use canonical UTC strings for direct native writes');
        }
        if ($value !== '') {
            if ($code === 'TIMEZONE') {
                EventTime::timezone($value);
            } else {
                EventTime::display($value, 'UTC');
            }
        }
    }

    /** @return array<string, array<string, mixed>> */
    public static function definitions(int $block): array
    {
        $result = [];
        $rows = \CIBlockProperty::GetList([], ['IBLOCK_ID' => $block]);
        while ($row = $rows->Fetch()) {
            $result[$row['CODE']] = $row;
        }

        return $result;
    }

    public static function stored(int $block, int $id, string $code): string
    {
        if ($id <= 0) {
            return '';
        }
        $row = \CIBlockElement::GetProperty($block, $id, [], ['CODE' => $code])->Fetch();

        return (string) ($row['VALUE'] ?? '');
    }

    public static function venueTimezone(int $venue): string
    {
        $row = ElementTable::getRow(['select' => ['IBLOCK_ID'], 'filter' => ['=ID' => $venue]]);
        if ($row === null || ContentScope::kind((int) $row['IBLOCK_ID']) !== 'venues') {
            throw new \DomainException('Select a venue');
        }
        $zone = self::stored((int) $row['IBLOCK_ID'], $venue, 'TIMEZONE');
        EventTime::timezone($zone);

        return $zone;
    }

    /** @param array<int|string, mixed> $values
     *  @param array<string, mixed> $property
     */
    private static function incoming(array $values, array $property, mixed $default): mixed
    {
        $keys = array_intersect([$property['CODE'] ?? '', (int) ($property['ID'] ?? 0)], array_keys($values));
        if (count($keys) > 1) {
            throw new \DomainException('Duplicate property selector');
        }

        return $keys === [] ? $default : self::single($values[reset($keys)]);
    }

    public static function single(mixed $value): mixed
    {
        if (is_array($value)) {
            if (array_key_exists('LOCAL', $value)) {
                return $value;
            }
            if (array_key_exists('VALUE', $value)) {
                if (array_diff(array_keys($value), ['VALUE', 'DESCRIPTION']) !== []) {
                    throw new \DomainException('Invalid single-value wrapper');
                }

                return self::single($value['VALUE']);
            }
            if (count($value) > 1) {
                throw new \DomainException('Expected one value');
            }

            return $value === [] ? '' : self::single(reset($value));
        }

        return $value === null || $value === false ? '' : $value;
    }
}
