<?php

declare(strict_types=1);

namespace EventHub\Content;

final class OrganizerAssignments
{
    /** @var \WeakMap<\CIBlockElement, array{element: int, block: int, ids: list<string>}>|null */
    private static ?\WeakMap $prepared = null;

    /** @param array<string, mixed> $row
     *  @param array<string, mixed>|null $stored
     */
    public static function check(array $row, ?array $stored, bool $preflight): void
    {
        $native = self::nativeOperation();
        if ($preflight && $native !== null && self::$prepared !== null) {
            unset(self::$prepared[$native]);
        }
        $ids = $row['PROPERTIES']['ORGANIZERS'] ?? [];
        if (!is_array($ids) || count($ids) > 100 || count(array_unique($ids, SORT_STRING)) !== count($ids)) {
            throw new \DomainException('ORGANIZERS');
        }
        $ids = array_map(OrganizerDirectory::id(...), array_values($ids));
        $previous = array_values($stored['PROPERTIES']['ORGANIZERS'] ?? []);
        sort($ids, SORT_STRING);
        sort($previous, SORT_STRING);
        if ($ids === $previous) {
            return;
        }
        $prepared = $native === null ? null : (self::$prepared[$native] ?? null);
        if (!$preflight && $prepared !== null && $prepared['block'] === (int) $row['IBLOCK_ID']
            && ($prepared['element'] === 0 || $prepared['element'] === (int) $row['ID']) && $prepared['ids'] === $ids) {
            return;
        }
        OrganizerDirectory::verifyMany($ids);
        if ($preflight && $native !== null) {
            self::$prepared ??= new \WeakMap();
            self::$prepared[$native] = ['element' => (int) $row['ID'], 'block' => (int) $row['IBLOCK_ID'], 'ids' => $ids];
        }
    }

    private static function nativeOperation(): ?\CIBlockElement
    {
        // Native Add/Update invoke setters after main-field SQL. Reuse only their exact preflight;
        // an independent setter has no active native frame and must verify again.
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 20) as $frame) {
            if (in_array($frame['function'], ['Add', 'Update'], true) && ($frame['object'] ?? null) instanceof \CIBlockElement) {
                return $frame['object'];
            }
        }
        return null;
    }
}
