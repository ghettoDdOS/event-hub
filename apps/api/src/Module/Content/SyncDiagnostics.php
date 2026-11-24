<?php

declare(strict_types=1);

namespace App\Module\Content;

use Doctrine\DBAL\Connection;

final readonly class SyncDiagnostics
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $json = $this->connection->fetchOne("SELECT json_build_object(
            'generation',generation,'checksum',checksum,'snapshotId',snapshot_id,
            'lastAttemptAt',last_attempt_at,'lastSuccessAt',last_success_at,
            'ageSeconds',CASE WHEN last_success_at IS NULL THEN NULL ELSE GREATEST(0,EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP-last_success_at))::bigint) END,
            'result',result,'durationMs',duration_ms)::text FROM content_sync_state WHERE id=1");
        if (!is_string($json)) {
            throw new SyncFailure('storage_unavailable');
        }

        return SnapshotSchema::object(json_decode($json, true, 16, JSON_THROW_ON_ERROR));
    }
}
