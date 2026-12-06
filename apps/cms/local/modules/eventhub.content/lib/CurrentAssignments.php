<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Iblock\IblockTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;

final class CurrentAssignments
{
    /** @return array{eventId: string, organizerIds: list<string>, checkedAt: string} */
    public static function read(string $uuid): array
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid)) {
            throw new ServiceProblem(404, 'EVENT_NOT_AVAILABLE');
        }
        [$db, $revision] = self::beginRead();
        $escaped = $db->getSqlHelper()->forSql($uuid);
        $rows = $db->query("SELECT E.ID, E.XML_ID
            FROM b_iblock_element E
            INNER JOIN b_iblock B ON B.ID=E.IBLOCK_ID AND B.IBLOCK_TYPE_ID='eventhub' AND B.CODE='events'
            INNER JOIN b_eventhub_content_protection G ON G.ELEMENT_ID=E.ID AND G.EVENT_UUID=E.XML_ID
            WHERE E.XML_ID='$escaped'");
        $first = $rows->fetch();
        if (!$first) {
            throw new ServiceProblem(404, 'EVENT_NOT_AVAILABLE');
        }
        $row = ContentState::load((int) $first['ID']);
        if ($row === null || $row['XML_ID'] !== $uuid) {
            throw new ServiceProblem(404, 'EVENT_NOT_AVAILABLE');
        }
        $ids = $row['PROPERTIES']['ORGANIZERS'] ?? [];
        if (!is_array($ids) || count($ids) > 100 || count(array_unique($ids, SORT_STRING)) !== count($ids)) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !mb_check_encoding($id, 'UTF-8') || mb_strlen($id) < 1 || mb_strlen($id) > 128 || !preg_match('/^\S+$/uD', $id)) {
                throw new ServiceProblem(503, 'CONTENT_NOT_READY');
            }
        }
        self::finishRead($db, $revision);

        return ['eventId' => $uuid, 'organizerIds' => array_values($ids), 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /** @return array{eventIds: list<string>, nextCursor: ?string} */
    public static function events(string $organizer, int $pageSize, ?string $afterEventId): array
    {
        [$db, $revision] = self::beginRead();
        $block = IblockTable::getRow([
            'select' => ['ID', 'VERSION'],
            'filter' => ['=IBLOCK_TYPE_ID' => 'eventhub', '=CODE' => 'events'],
        ]);
        if ($block === null || (int) $block['VERSION'] !== 2) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        if ($pageSize < 1 || $pageSize > 100) {
            throw new ServiceProblem(400, 'INVALID_REQUEST');
        }
        $id = (int) $block['ID'];
        $property = $db->query("SELECT ID FROM b_iblock_property
            WHERE IBLOCK_ID=$id AND CODE='ORGANIZERS' AND MULTIPLE='Y' AND PROPERTY_TYPE='S'")->fetch();
        if (!$property) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        $propertyId = (int) $property['ID'];
        $sql = $db->getSqlHelper();
        $organizer = $sql->forSql($organizer);
        $after = $sql->forSql($afterEventId ?? '');
        $limit = $pageSize + 1;
        // The UUID comes from the publication guard; opaque organizer IDs match by bytes.
        $rows = $db->query("SELECT G.EVENT_UUID
            FROM b_eventhub_content_protection G
            INNER JOIN b_iblock_element E ON E.ID=G.ELEMENT_ID AND E.XML_ID=G.EVENT_UUID AND E.IBLOCK_ID=$id
            WHERE G.IBLOCK_ID=$id AND G.EVENT_UUID>'$after'
            AND EXISTS (SELECT 1 FROM b_iblock_element_prop_m$id M
                WHERE M.IBLOCK_ELEMENT_ID=E.ID AND M.IBLOCK_PROPERTY_ID=$propertyId
                    AND M.VALUE=CAST('$organizer' AS BINARY))
            ORDER BY G.EVENT_UUID ASC LIMIT $limit")->fetchAll();
        self::finishRead($db, $revision);
        $events = array_map(static fn(array $row): string => (string) $row['EVENT_UUID'], $rows);
        if (count($events) <= $pageSize) {
            return ['eventIds' => $events, 'nextCursor' => null];
        }
        array_pop($events);
        return ['eventIds' => $events, 'nextCursor' => $events[$pageSize - 1]];
    }

    /** @return array{MysqliConnection, string} */
    private static function beginRead(): array
    {
        $db = Application::getConnection();
        if (!$db instanceof MysqliConnection || $db->isPersistent()) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        ContentLock::requireIdle();
        $revision = self::revision($db);
        self::idleWriter($db);
        return [$db, $revision];
    }

    private static function finishRead(MysqliConnection $db, string $revision): void
    {
        self::idleWriter($db);
        if (self::revision($db) !== $revision) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
    }

    private static function revision(MysqliConnection $db): string
    {
        $row = $db->query('SELECT REVISION FROM b_eventhub_content_revision WHERE SINGLETON_ID=1')->fetch();
        if (!$row || !ctype_digit((string) $row['REVISION'])) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        return (string) $row['REVISION'];
    }

    private static function idleWriter(MysqliConnection $db): void
    {
        $name = 'eventhub.content.' . substr(hash('sha256', $db->getDatabase()), 0, 40);
        if ($db->query("SELECT IS_USED_LOCK('$name') AS OWNER")->fetch()['OWNER'] !== null) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
    }
}
