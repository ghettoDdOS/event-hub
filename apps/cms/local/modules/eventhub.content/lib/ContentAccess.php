<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Iblock\IblockTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;
use Bitrix\Main\UserGroupTable;
use Bitrix\Main\UserTable;

final class ContentAccess
{
    /** @var array{id: int, capacity: string}|null */
    private static ?array $propertyWrite = null;
    private static ?\CIBlockElement $hideWriter = null;
    private static int $hideTarget = 0;

    public static function administrator(): bool
    {
        return in_array('administrator', self::roles(), true);
    }

    public static function editor(): bool
    {
        return array_intersect(self::roles(), ['administrator', 'marketer']) !== [];
    }

    public static function organizer(): bool
    {
        return in_array('organizer', self::roles(), true);
    }

    /** @return list<string> */
    private static function roles(): array
    {
        $user = isset($GLOBALS['USER']) ? (int) $GLOBALS['USER']->GetID() : 0;
        if ($user <= 0 || UserTable::getRow(['select' => ['ID'], 'filter' => ['=ID' => $user, '=ACTIVE' => 'Y']]) === null) {
            return [];
        }
        $result = [];
        $now = time();
        $memberships = UserGroupTable::getList([
            'select' => ['GROUP_ID', 'CODE' => 'GROUP.STRING_ID', 'DATE_ACTIVE_FROM', 'DATE_ACTIVE_TO'],
            'filter' => ['=USER_ID' => $user, '=GROUP.ACTIVE' => 'Y'],
        ]);
        while ($membership = $memberships->fetch()) {
            if ($membership['DATE_ACTIVE_FROM'] !== null && $membership['DATE_ACTIVE_FROM']->getTimestamp() > $now
                || $membership['DATE_ACTIVE_TO'] !== null && $membership['DATE_ACTIVE_TO']->getTimestamp() < $now) {
                continue;
            }
            $role = (int) $membership['GROUP_ID'] === 1 ? 'administrator' : match ($membership['CODE']) {
                'eventhub_content_marketer' => 'marketer',
                'eventhub_content_organizer' => 'organizer',
                default => null,
            };
            if ($role !== null) {
                $result[] = $role;
            }
        }
        return $result;
    }

    public static function requireEditor(): void
    {
        if (!self::editor()) {
            throw new \DomainException('Content editor permission is required');
        }
    }

    /** @param array<string, mixed> $fields */
    public static function nativeWrite(array $fields, bool $update): void
    {
        if (self::editor()) {
            return;
        }
        if ($update && self::$hideWriter !== null && (int) ($fields['ID'] ?? 0) === self::$hideTarget) {
            foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
                if ($frame['function'] === 'Update' && ($frame['object'] ?? null) === self::$hideWriter) {
                    return;
                }
            }
        }
        throw new \DomainException('Use the authorized assigned-event action');
    }

    /** @param array<int, array<string, mixed>> $selected */
    public static function propertyWrite(int $id, mixed $values, mixed $selector, array $selected): void
    {
        if (self::editor()) {
            return;
        }
        $permit = self::$propertyWrite;
        self::$propertyWrite = null;
        if ($permit === null || $permit['id'] !== $id || !is_array($values) || !is_array($selector)
            || count($values) !== 1 || !array_key_exists('SEAT_CAPACITY', $values)
            || (string) $values['SEAT_CAPACITY'] !== $permit['capacity']) {
            throw new \DomainException('Use the authorized assigned-event action');
        }
    }

    /** @return array<string, mixed> */
    public static function assignedEvent(int $id): array
    {
        $organizer = self::currentOrganizer();
        $row = ContentState::load($id);
        if ($row === null || ContentScope::kind((int) $row['IBLOCK_ID']) !== 'events'
            || !in_array($organizer, $row['PROPERTIES']['ORGANIZERS'] ?? [], true)) {
            throw new \DomainException('Current event assignment is required');
        }
        return $row;
    }

    /** @return array{items: list<array{ID: int, NAME: string}>, next: bool} */
    public static function assignedEvents(int $page): array
    {
        if ($page < 1 || $page > 10000) {
            throw new \DomainException('Invalid event page');
        }
        $organizer = self::currentOrganizer();
        $block = IblockTable::getRow([
            'select' => ['ID', 'VERSION'],
            'filter' => ['=IBLOCK_TYPE_ID' => 'eventhub', '=CODE' => 'events'],
        ]);
        if ($block === null || (int) $block['VERSION'] !== 2) {
            throw new \DomainException('Event structure is unavailable');
        }
        $id = (int) $block['ID'];
        $db = Application::getConnection();
        if (!$db instanceof MysqliConnection) {
            throw new \DomainException('Event listing requires the supported CMS connection');
        }
        $organizer = $db->getSqlHelper()->forSql($organizer);
        $offset = ($page - 1) * 20;
        // Native property collation may fold distinct opaque IDs. Match bytes before pagination.
        $rows = $db->query("SELECT E.ID,E.NAME FROM b_iblock_element E WHERE E.IBLOCK_ID=$id
            AND EXISTS (SELECT 1 FROM b_iblock_element_prop_m$id M
                INNER JOIN b_iblock_property P ON P.ID=M.IBLOCK_PROPERTY_ID
                WHERE M.IBLOCK_ELEMENT_ID=E.ID AND P.IBLOCK_ID=$id AND P.CODE='ORGANIZERS'
                    AND M.VALUE=CAST('$organizer' AS BINARY))
            ORDER BY E.ID ASC LIMIT 21 OFFSET $offset")->fetchAll();
        $next = count($rows) > 20;
        if ($next) {
            array_pop($rows);
        }
        return [
            'items' => array_map(static fn(array $row): array => ['ID' => (int) $row['ID'], 'NAME' => (string) $row['NAME']], $rows),
            'next' => $next,
        ];
    }

    public static function currentOrganizer(): string
    {
        if (!in_array('organizer', self::roles(), true)) {
            throw new \DomainException('Current CMS organizer permission is required');
        }
        $organizer = OrganizerBindings::get((int) $GLOBALS['USER']->GetID());
        if ($organizer === null) {
            throw new \DomainException('Current organizer binding is required');
        }
        OrganizerDirectory::verifyMany([$organizer]);
        if (!self::organizer() || OrganizerBindings::get((int) $GLOBALS['USER']->GetID()) !== $organizer) {
            throw new \DomainException('Current CMS organizer permission was revoked');
        }
        return $organizer;
    }

    /** @param array<string, mixed> $fields */
    public static function change(int $id, array $fields): void
    {
        if ($fields === [] || array_diff(array_keys($fields), ['capacity', 'hide']) !== []
            || isset($fields['hide']) && $fields['hide'] !== 'Y'
            || array_key_exists('hide', $fields) && $fields['hide'] === null) {
            throw new \DomainException('Only capacity and hiding are permitted');
        }
        if (array_key_exists('capacity', $fields)
            && ((!is_string($fields['capacity']) && !is_int($fields['capacity']))
                || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $fields['capacity'])
                || (int) $fields['capacity'] > 2147483647)) {
            throw new \DomainException('A positive integer capacity is required');
        }
        ContentMutation::acquire();
        ContentLock::requireIdle();
        $row = self::assignedEvent($id);
        $connection = Application::getConnection();
        if (!$connection instanceof MysqliConnection) {
            throw new \DomainException('Content changes require the supported CMS connection');
        }
        $connection->startTransaction();
        try {
            if (isset($fields['capacity'])) {
                self::$propertyWrite = ['id' => $id, 'capacity' => (string) $fields['capacity']];
                \CIBlockElement::SetPropertyValuesEx($id, (int) $row['IBLOCK_ID'], ['SEAT_CAPACITY' => (string) $fields['capacity']]);
            }
            if (isset($fields['hide'])) {
                self::$hideWriter = new \CIBlockElement();
                self::$hideTarget = $id;
                if (!self::$hideWriter->Update($id, ['ACTIVE' => 'N'])) {
                    throw new \DomainException('Event could not be hidden');
                }
            }
            $connection->commitTransaction();
        } catch (\Throwable $error) {
            $connection->rollbackTransaction();
            throw new \DomainException('Assigned event change could not be saved');
        } finally {
            self::$propertyWrite = null;
            self::$hideWriter = null;
            self::$hideTarget = 0;
        }
    }
}
