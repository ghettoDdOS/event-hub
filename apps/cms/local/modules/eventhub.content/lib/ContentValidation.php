<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\Localization\Loc;
use EventHub\Content\Storage\ProtectionTable;

final class ContentValidation
{
    /** @param array<string, mixed> $fields */
    public static function beforeAdd(array &$fields): bool
    {
        return self::prepare($fields, null);
    }

    /** @param array<string, mixed> $fields */
    public static function beforeUpdate(array &$fields): bool
    {
        return self::prepare($fields, ContentState::load((int) ($fields['ID'] ?? 0)));
    }

    /** @param array<string, mixed> $fields
     *  @param array<string, mixed>|null $stored
     */
    private static function prepare(array $fields, ?array $stored): bool
    {
        $block = (int) ($stored['IBLOCK_ID'] ?? $fields['IBLOCK_ID'] ?? 0);
        if (ContentScope::kind($block) === null) {
            return true;
        }
        try {
            foreach (array_keys($fields) as $key) {
                $canonical = strtoupper(ltrim($key, '~'));
                if (in_array($canonical, ['NAME', 'ACTIVE', 'ACTIVE_FROM', 'ACTIVE_TO'], true) && $canonical !== $key) {
                    throw new \DomainException($canonical);
                }
            }
            $row = array_replace($stored ?? ['ID' => 0, 'IBLOCK_ID' => $block, 'ACTIVE' => 'Y', 'PROPERTIES' => []], $fields);
            if (is_array($row['DETAIL_PICTURE'] ?? null)) {
                $picture = $row['DETAIL_PICTURE'];
                $row['DETAIL_PICTURE'] = !empty($picture['tmp_name'])
                    ? 1
                    : (($picture['del'] ?? '') === 'Y' ? 0 : ($stored['DETAIL_PICTURE'] ?? 0));
            }
            if (isset($fields['PROPERTY_VALUES']) && $fields['PROPERTY_VALUES'] !== []) {
                $row = ContentState::withProperties($row, $fields['PROPERTY_VALUES'], true);
            }
            self::check($row, $stored, true);
        } catch (\DomainException $exception) {
            Loc::loadMessages(__FILE__);
            $GLOBALS['APPLICATION']->ThrowException(Loc::getMessage('EVENTHUB_CONTENT_INVALID_PUBLICATION', ['#FIELD#' => htmlspecialcharsbx($exception->getMessage())]));

            return false;
        }

        return true;
    }

    /** @param array<int|string, mixed> $values */
    public static function propertyValuesEx(int $id, int $block, array $values): void
    {
        self::properties($id, $values, false);
    }

    /** @param array<int, array<string, mixed>> $selected */
    public static function propertyValues(int $id, int $block, mixed $values, int|string|false $code = false, array $selected = []): void
    {
        if ($code !== false) {
            $patch = [];
            foreach ($selected as $property) {
                $patch[(int) $property['ID']] = $values;
            }
            self::properties($id, $patch, false);
        } else {
            self::properties($id, $values, true);
        }
    }

    private static function properties(int $id, mixed $values, bool $replace): void
    {
        $row = ContentState::load($id);
        if ($row === null) {
            return;
        }
        if (!is_array($values)) {
            throw new \DomainException('PROPERTY_VALUES');
        }
        self::check(ContentState::withProperties($row, $values, $replace), $row);
    }

    /** @param array<string, mixed> $row
     *  @param array<string, mixed>|null $stored
     */
    private static function check(array $row, ?array $stored, bool $preflight = false): void
    {
        $kind = ContentScope::kind((int) $row['IBLOCK_ID']);
        if ($kind === 'events') {
            if (($row['PROPERTIES']['ARCHIVED'] ?? 'N') === 'Y'
                && (($row['ACTIVE'] ?? '') === 'Y' || (int) $row['ID'] <= 0
                    || ProtectionTable::getByPrimary((int) $row['ID'])->fetch() === false)) {
                throw new \DomainException('ARCHIVED');
            }
            if (self::required($row) || ($stored !== null && self::required($stored))) {
                self::event($row, []);
            }
            OrganizerAssignments::check($row, $stored, $preflight);

            return;
        }
        foreach (self::referencingEvents($kind, (int) $row['ID']) as $id) {
            $event = ContentState::load($id);
            if ($event !== null && self::required($event)) {
                self::event($event, [(int) $row['ID'] => $row]);
            }
        }
    }

    /** @param array<string, mixed> $row */
    public static function required(array $row): bool
    {
        return ($row['ACTIVE'] ?? '') === 'Y'
            || ((int) $row['ID'] > 0 && ProtectionTable::getByPrimary((int) $row['ID'])->fetch() !== false);
    }

    /** @return list<int> */
    public static function referencingEvents(?string $kind, int $id): array
    {
        $blocks = [];
        $rows = \CIBlock::GetList([], ['TYPE' => 'eventhub', 'CHECK_PERMISSIONS' => 'N']);
        while ($block = $rows->Fetch()) {
            $blocks[$block['CODE']] = (int) $block['ID'];
        }
        if ($id <= 0 || !isset($blocks['events'])) {
            return [];
        }
        if ($kind === 'cities') {
            $venues = self::ids(['IBLOCK_ID' => $blocks['venues'], 'PROPERTY_CITY' => $id]);

            return $venues === [] ? [] : self::ids(['IBLOCK_ID' => $blocks['events'], 'PROPERTY_VENUE' => $venues]);
        }
        $code = ['venues' => 'VENUE', 'speakers' => 'SPEAKERS', 'topics' => 'TOPICS'][$kind] ?? null;

        return $code === null ? [] : self::ids(['IBLOCK_ID' => $blocks['events'], 'PROPERTY_' . $code => $id]);
    }

    /** @param array<string, mixed> $filter
     *  @return list<int>
     */
    private static function ids(array $filter): array
    {
        $result = [];
        $rows = \CIBlockElement::GetList([], $filter + ['CHECK_PERMISSIONS' => 'N'], false, false, ['ID']);
        while ($row = $rows->Fetch()) {
            $result[] = (int) $row['ID'];
        }

        return array_values(array_unique($result));
    }

    /** @param array<string, mixed> $row
     *  @param array<int, array<string, mixed>> $overrides
     */
    private static function event(array $row, array $overrides): void
    {
        self::name($row);
        $p = $row['PROPERTIES'];
        foreach (['DESCRIPTION', 'PROGRAM'] as $prefix) {
            self::pair($p, $prefix, true, true);
        }
        foreach (['ACTIVE_FROM', 'ACTIVE_TO'] as $field) {
            if (!empty($row[$field])) {
                throw new \DomainException($field);
            }
        }
        self::integer($p['SEAT_CAPACITY'] ?? '', 1, 2147483647, 'SEAT_CAPACITY');
        $price = self::integer($p['PRICE_KOPECKS'] ?? '', 0, 9007199254740991, 'PRICE_KOPECKS');
        foreach (ContentTime::MOMENTS as $code) {
            if (!is_string($p[$code] ?? null) || $p[$code] === '') {
                throw new \DomainException($code);
            }
            EventTime::display($p[$code], 'UTC');
        }
        $starts = new \DateTimeImmutable($p['STARTS_AT_UTC']);
        $opens = new \DateTimeImmutable($p['REGISTRATION_OPENS_AT_UTC']);
        if ($opens >= $starts->modify($price > 0 ? '-15 minutes' : '+0 seconds')) {
            throw new \DomainException('REGISTRATION_OPENS_AT_UTC');
        }
        if (!empty($row['DETAIL_PICTURE'])) {
            self::pair($p, 'COVER_ALT', false, true);
        }
        $venue = self::reference($p['VENUE'] ?? '', 'venues', $overrides, 'VENUE');
        self::name($venue);
        self::pair($venue['PROPERTIES'], 'ADDRESS', false, true);
        EventTime::timezone($venue['PROPERTIES']['TIMEZONE'] ?? '');
        self::name(self::reference($venue['PROPERTIES']['CITY'] ?? '', 'cities', $overrides, 'CITY'));
        foreach (['SPEAKERS' => 'speakers', 'TOPICS' => 'topics'] as $code => $kind) {
            $values = self::list($p[$code] ?? [], $code);
            foreach ($values as $id) {
                $dictionary = self::reference($id, $kind, $overrides, $code);
                self::name($dictionary);
                if ($kind === 'speakers') {
                    self::pair($dictionary['PROPERTIES'], 'BIO', true, false);
                    self::pair($dictionary['PROPERTIES'], 'POSITION', false, false);
                }
            }
        }
        foreach (self::list($p['ORGANIZERS'] ?? [], 'ORGANIZERS') as $organizer) {
            if (!is_string($organizer) || !mb_check_encoding($organizer, 'UTF-8') || mb_strlen($organizer) < 1 || mb_strlen($organizer) > 128
                || !preg_match('/^\S+$/uD', $organizer)) {
                throw new \DomainException('ORGANIZERS');
            }
        }
    }

    private static function integer(mixed $value, int $min, int $max, string $field): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^(0|[1-9][0-9]*)$/D', (string) $value)
            || strlen((string) $value) > strlen((string) $max)
            || (int) $value < $min || (int) $value > $max) {
            throw new \DomainException($field);
        }

        return (int) $value;
    }

    /** @param array<int, array<string, mixed>> $overrides
     *  @return array<string, mixed>
     */
    private static function reference(mixed $id, string $kind, array $overrides, string $field): array
    {
        $id = self::integer($id, 1, PHP_INT_MAX, $field);
        $row = $overrides[$id] ?? ContentState::load($id);
        if ($row === null || ContentScope::kind((int) $row['IBLOCK_ID']) !== $kind) {
            throw new \DomainException($field);
        }

        return $row;
    }

    /** @return list<mixed> */
    private static function list(mixed $values, string $field): array
    {
        if (!is_array($values) || count($values) > 100 || count(array_filter($values, 'is_scalar')) !== count($values)
            || count(array_unique(array_map('strval', $values))) !== count($values)) {
            throw new \DomainException($field);
        }

        return array_values($values);
    }

    /** @param array<string, mixed> $row */
    private static function name(array $row): void
    {
        self::text($row['NAME'] ?? '', false, 'NAME');
        self::text($row['PROPERTIES']['NAME_EN'] ?? '', false, 'NAME_EN');
    }

    /** @param array<string, mixed> $properties */
    private static function pair(array $properties, string $prefix, bool $rich, bool $required): void
    {
        $ru = $properties[$prefix . '_RU'] ?? '';
        $en = $properties[$prefix . '_EN'] ?? '';
        if ($required || $ru !== '' || $en !== '') {
            self::text($ru, $rich, $prefix . '_RU');
            self::text($en, $rich, $prefix . '_EN');
        }
    }

    private static function text(mixed $value, bool $rich, string $field): void
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > ($rich ? 63200 : 512)) {
            throw new \DomainException($field);
        }
        $plain = $rich ? html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value;
        if (!preg_match('/[^\s\p{Z}]/u', $plain)) {
            throw new \DomainException($field);
        }
    }
}
