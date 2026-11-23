<?php

declare(strict_types=1);

namespace EventHub\Content;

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
        $db = Application::getConnection();
        if (!$db instanceof MysqliConnection || $db->isPersistent()) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        ContentLock::requireIdle();
        $revision = self::revision($db);
        self::idleWriter($db);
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
        self::idleWriter($db);
        if (self::revision($db) !== $revision) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }

        return ['eventId' => $uuid, 'organizerIds' => array_values($ids), 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z')];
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
