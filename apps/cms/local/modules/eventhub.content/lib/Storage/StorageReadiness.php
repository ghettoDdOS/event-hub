<?php

declare(strict_types=1);

namespace EventHub\Content\Storage;

use Bitrix\Main\DB\MysqliConnection;

final class StorageReadiness
{
    public static function isReady(MysqliConnection $connection): bool
    {
        $columns = [
            'b_eventhub_content_protection' => [
                'ELEMENT_ID' => ['int'], 'IBLOCK_ID' => ['int'],
                'EVENT_UUID' => ['char(36)', 'ascii_bin'], 'PROTECTED_AT' => ['datetime'],
            ],
            'b_eventhub_content_snapshot' => [
                'TOKEN_HASH' => ['char(64)', 'ascii_bin'], 'SCHEMA_VERSION' => ['smallint unsigned'],
                'CREATED_AT' => ['datetime'], 'EXPIRES_AT' => ['datetime'],
                'CHECKSUM' => ['char(64)', 'ascii_bin'], 'ITEM_COUNT' => ['int unsigned'],
            ],
            'b_eventhub_content_snapshot_item' => [
                'TOKEN_HASH' => ['char(64)', 'ascii_bin'], 'ITEM_UUID' => ['char(36)', 'ascii_bin'],
                'DOCUMENT' => ['longtext', 'utf8mb4_unicode_ci'],
            ],
            'b_eventhub_content_organizer_binding' => [
                'CMS_USER_ID' => ['int'], 'ORGANIZER_ID' => ['varchar(128)', 'utf8mb4_bin'], 'BOUND_AT' => ['datetime'],
            ],
            'b_eventhub_content_revision' => [
                'SINGLETON_ID' => ['tinyint unsigned'], 'REVISION' => ['bigint unsigned'],
            ],
            'b_eventhub_content_snapshot_delivery' => [
                'TOKEN_HASH' => ['char(64)', 'ascii_bin'], 'SNAPSHOT_UUID' => ['char(36)', 'ascii_bin'],
                'PAGE_SIZE' => ['tinyint unsigned'], 'REVISION' => ['bigint unsigned'],
                'CACHE_UNTIL' => ['datetime'], 'MANIFEST' => ['longtext', 'utf8mb4_unicode_ci'],
            ],
            'b_eventhub_content_snapshot_page' => [
                'TOKEN_HASH' => ['char(64)', 'ascii_bin'], 'PAGE_INDEX' => ['smallint unsigned'],
                'DOCUMENT' => ['longtext', 'utf8mb4_unicode_ci'],
            ],
        ];
        $uniqueKeys = [
            'b_eventhub_content_protection' => [['ELEMENT_ID'], ['EVENT_UUID']],
            'b_eventhub_content_snapshot' => [['TOKEN_HASH']],
            'b_eventhub_content_snapshot_item' => [['TOKEN_HASH', 'ITEM_UUID']],
            'b_eventhub_content_organizer_binding' => [['CMS_USER_ID']],
            'b_eventhub_content_revision' => [['SINGLETON_ID']],
            'b_eventhub_content_snapshot_delivery' => [['TOKEN_HASH'], ['SNAPSHOT_UUID']],
            'b_eventhub_content_snapshot_page' => [['TOKEN_HASH', 'PAGE_INDEX']],
        ];
        foreach ($columns as $table => $expected) {
            $found = [];
            $rows = $connection->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'");
            while ($column = $rows->fetch()) {
                $name = $column['COLUMN_NAME'];
                if (!isset($expected[$name])) {
                    continue;
                }
                if ($column['IS_NULLABLE'] !== 'NO' || $column['COLUMN_TYPE'] !== $expected[$name][0]
                    || $column['COLLATION_NAME'] !== ($expected[$name][1] ?? null)) {
                    return false;
                }
                $found[$name] = true;
            }
            if (count($found) !== count($expected)) {
                return false;
            }
            $keys = [];
            $rows = $connection->query("SELECT INDEX_NAME, COLUMN_NAME, SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND NON_UNIQUE = 0 ORDER BY INDEX_NAME, SEQ_IN_INDEX");
            while ($key = $rows->fetch()) {
                if ($key['SUB_PART'] !== null) {
                    return false;
                }
                $keys[$key['INDEX_NAME']][] = $key['COLUMN_NAME'];
            }
            if (($keys['PRIMARY'] ?? []) !== $uniqueKeys[$table][0]) {
                return false;
            }
            foreach ($uniqueKeys[$table] as $required) {
                if (!in_array($required, $keys, true)) {
                    return false;
                }
            }
        }
        foreach (['b_eventhub_content_snapshot_delivery', 'b_eventhub_content_snapshot_page'] as $table) {
            $foreignKeys = $connection->query("SELECT K.COLUMN_NAME,K.REFERENCED_TABLE_NAME,K.REFERENCED_COLUMN_NAME,R.DELETE_RULE
                FROM information_schema.KEY_COLUMN_USAGE K
                INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS R ON R.CONSTRAINT_SCHEMA=K.CONSTRAINT_SCHEMA AND R.TABLE_NAME=K.TABLE_NAME AND R.CONSTRAINT_NAME=K.CONSTRAINT_NAME
                WHERE K.TABLE_SCHEMA=DATABASE() AND K.TABLE_NAME='$table'")->fetchAll();
            if ($foreignKeys !== [['COLUMN_NAME' => 'TOKEN_HASH', 'REFERENCED_TABLE_NAME' => 'b_eventhub_content_snapshot', 'REFERENCED_COLUMN_NAME' => 'TOKEN_HASH', 'DELETE_RULE' => 'CASCADE']]) {
                return false;
            }
        }
        if ($connection->query('SELECT SINGLETON_ID FROM b_eventhub_content_revision WHERE SINGLETON_ID=1')->fetch() === false) {
            return false;
        }
        $relationship = $connection->query("SELECT K.COLUMN_NAME, K.REFERENCED_TABLE_NAME, K.REFERENCED_COLUMN_NAME, R.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE K
            INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS R
                ON R.CONSTRAINT_SCHEMA = K.CONSTRAINT_SCHEMA AND R.TABLE_NAME = K.TABLE_NAME AND R.CONSTRAINT_NAME = K.CONSTRAINT_NAME
            WHERE K.TABLE_SCHEMA = DATABASE() AND K.TABLE_NAME = 'b_eventhub_content_snapshot_item'")->fetchAll();

        return count($relationship) === 1 && $relationship[0] === [
            'COLUMN_NAME' => 'TOKEN_HASH',
            'REFERENCED_TABLE_NAME' => 'b_eventhub_content_snapshot',
            'REFERENCED_COLUMN_NAME' => 'TOKEN_HASH',
            'DELETE_RULE' => 'CASCADE',
        ];
    }
}
