<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;
use Bitrix\Main\UuidGenerator;

final class ContentSnapshot
{
    /** @return array<string, mixed> */
    public static function create(int $pageSize): array
    {
        if ($pageSize < 1 || $pageSize > 100) {
            throw new ServiceProblem(400, 'INVALID_REQUEST');
        }
        $deadline = hrtime(true) + 1_800_000_000;
        $db = self::connection();
        ContentLock::requireIdle();
        $lock = 'eventhub.snapshot.' . substr(hash('sha256', $db->getDatabase()), 0, 40);
        if ((int) $db->query("SELECT GET_LOCK('$lock',0) AS ACQUIRED")->fetch()['ACQUIRED'] !== 1) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        $transaction = false;
        $writeTransaction = false;
        try {
            if (!ContentReadiness::isReady()) {
                throw new ServiceProblem(503, 'CONTENT_NOT_READY');
            }
            // Revision before owner check closes the gap between observing idle and opening the view.
            $revision = self::revision($db);
            self::idleWriter($db);
            $cached = $db->query("SELECT D.MANIFEST FROM b_eventhub_content_snapshot_delivery D
                INNER JOIN b_eventhub_content_snapshot S ON S.TOKEN_HASH=D.TOKEN_HASH
                WHERE D.REVISION=$revision AND D.PAGE_SIZE=$pageSize AND D.CACHE_UNTIL>UTC_TIMESTAMP() AND S.EXPIRES_AT>UTC_TIMESTAMP()
                ORDER BY D.CACHE_UNTIL DESC LIMIT 1")->fetch();
            if ($cached) {
                self::stable($db, $revision);
                return json_decode($cached['MANIFEST'], true, 32, JSON_THROW_ON_ERROR);
            }
            $db->queryExecute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->queryExecute('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            $transaction = true;
            if (self::revision($db) !== $revision) {
                throw new ServiceProblem(503, 'CONTENT_NOT_READY');
            }
            $items = (new SnapshotSource($db, $deadline))->collect();
            $db->queryExecute('COMMIT');
            $transaction = false;
            self::stable($db, $revision);
            $pages = [];
            $metadata = [];
            $digests = '';
            $totalBytes = 0;
            foreach (array_chunk($items, $pageSize) as $index => $chunk) {
                $bytes = json_encode(['items' => $chunk], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $totalBytes += strlen($bytes);
                if ($index > 4095 || strlen($bytes) > 4194304 || $totalBytes > 33554432) {
                    throw new ServiceProblem(503, 'CONTENT_LIMIT_EXCEEDED');
                }
                $hash = hash('sha256', $bytes);
                $metadata[] = ['index' => $index, 'itemCount' => count($chunk), 'sha256' => $hash];
                $digests .= $hash . "\n";
                $pages[] = $bytes;
            }
            $now = time();
            $token = bin2hex(random_bytes(32));
            $handle = hash('sha256', $token);
            $manifest = ['schemaVersion' => '1', 'snapshotId' => UuidGenerator::generateV4(), 'token' => $token,
                'createdAt' => gmdate('Y-m-d\TH:i:s\Z', $now), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $now + 300),
                'pageSize' => $pageSize, 'totalItems' => count($items), 'checksum' => hash('sha256', $digests), 'pages' => $metadata];
            $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (strlen($json) > 1048576 || hrtime(true) >= $deadline) {
                throw new ServiceProblem(503, 'CONTENT_LIMIT_EXCEEDED');
            }
            $db->startTransaction();
            $transaction = true;
            $writeTransaction = true;
            $helper = $db->getSqlHelper();
            $created = gmdate('Y-m-d H:i:s', $now);
            $expires = gmdate('Y-m-d H:i:s', $now + 300);
            $cacheUntil = gmdate('Y-m-d H:i:s', $now + 5);
            $checksum = $manifest['checksum'];
            $count = count($items);
            $uuid = $manifest['snapshotId'];
            $db->queryExecute("INSERT INTO b_eventhub_content_snapshot (TOKEN_HASH,SCHEMA_VERSION,CREATED_AT,EXPIRES_AT,CHECKSUM,ITEM_COUNT)
                VALUES ('$handle',1,'$created','$expires','$checksum',$count)");
            $db->queryExecute("INSERT INTO b_eventhub_content_snapshot_delivery (TOKEN_HASH,SNAPSHOT_UUID,PAGE_SIZE,REVISION,CACHE_UNTIL,MANIFEST)
                VALUES ('$handle','$uuid',$pageSize,$revision,'$cacheUntil','" . $helper->forSql($json) . "')");
            foreach ($pages as $index => $bytes) {
                if (hrtime(true) >= $deadline) {
                    throw new ServiceProblem(503, 'CONTENT_NOT_READY');
                }
                $db->queryExecute("INSERT INTO b_eventhub_content_snapshot_page (TOKEN_HASH,PAGE_INDEX,DOCUMENT)
                    VALUES ('$handle',$index,'" . $helper->forSql($bytes) . "')");
            }
            self::stable($db, $revision);
            $db->commitTransaction();
            $transaction = false;
            // Expired handles are discarded in bounded batches; content and active handles are untouched.
            $db->queryExecute('DELETE FROM b_eventhub_content_snapshot WHERE EXPIRES_AT<=UTC_TIMESTAMP() LIMIT 10');

            return $manifest;
        } finally {
            if ($transaction) {
                if ($writeTransaction) {
                    $db->rollbackTransaction();
                } else {
                    $db->queryExecute('ROLLBACK');
                }
            }
            $db->query("SELECT RELEASE_LOCK('$lock')");
        }
    }

    public static function page(string $uuid, string $token, int $page): string
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) || !preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $token) || $page < 0 || $page > 4095) {
            throw new ServiceProblem(400, 'INVALID_REQUEST');
        }
        $db = self::connection();
        $handle = hash('sha256', $token);
        $uuid = $db->getSqlHelper()->forSql($uuid);
        $row = $db->query("SELECT P.DOCUMENT FROM b_eventhub_content_snapshot_page P
            INNER JOIN b_eventhub_content_snapshot S ON S.TOKEN_HASH=P.TOKEN_HASH
            INNER JOIN b_eventhub_content_snapshot_delivery D ON D.TOKEN_HASH=P.TOKEN_HASH
            WHERE P.TOKEN_HASH='$handle' AND D.SNAPSHOT_UUID='$uuid' AND P.PAGE_INDEX=$page AND S.EXPIRES_AT>UTC_TIMESTAMP()")->fetch();
        if (!$row) {
            throw new ServiceProblem(410, 'SNAPSHOT_EXPIRED');
        }
        return $row['DOCUMENT'];
    }

    private static function connection(): MysqliConnection
    {
        $db = Application::getConnection();
        if (!$db instanceof MysqliConnection || $db->isPersistent()) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        return $db;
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

    private static function stable(MysqliConnection $db, string $revision): void
    {
        self::idleWriter($db);
        if (self::revision($db) !== $revision) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
    }
}
