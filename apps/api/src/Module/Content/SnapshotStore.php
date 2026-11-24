<?php

declare(strict_types=1);

namespace App\Module\Content;

use Doctrine\DBAL\Connection;

final readonly class SnapshotStore
{
    public function __construct(private Connection $connection)
    {
    }

    public function apply(VerifiedSnapshot $snapshot, SyncLease $lease): bool
    {
        $lease->assertOwner($this->connection);
        $snapshot->remainingMilliseconds();
        if ($this->connection->isTransactionActive()) {
            throw new SyncFailure('transaction_active');
        }

        return $this->connection->transactional(function (Connection $db) use ($snapshot, $lease): bool {
            $db->executeStatement("SET LOCAL lock_timeout = '1s'");
            $this->timeout($snapshot);
            $state = $db->fetchAssociative('SELECT generation, checksum, source_created_at FROM content_sync_state WHERE id=1 FOR UPDATE');
            if (false === $state) {
                throw new SyncFailure('storage_unavailable');
            }
            if (is_string($state['source_created_at']) && new \DateTimeImmutable($snapshot->createdAt) < new \DateTimeImmutable($state['source_created_at'])) {
                throw new SyncFailure();
            }
            $generation = self::generation($state['generation']);
            $changed = $state['checksum'] !== $snapshot->checksum;
            if ($changed) {
                $db->executeStatement('CREATE TEMP TABLE content_incoming (id UUID PRIMARY KEY,kind VARCHAR(8) NOT NULL,document JSONB NOT NULL) ON COMMIT DROP');
                $batch = [];
                foreach ($snapshot->documents() as $document) {
                    $batch[] = $document;
                    if (100 === count($batch)) {
                        $this->stage($batch, $snapshot);
                        $batch = [];
                    }
                }
                if ([] !== $batch) {
                    $this->stage($batch, $snapshot);
                }
                $this->timeout($snapshot);
                if (true === $db->fetchOne("SELECT EXISTS (SELECT 1 FROM content_document D LEFT JOIN content_incoming I ON I.id=D.id
                    WHERE (D.kind='event' AND I.id IS NULL) OR (I.id IS NOT NULL AND I.kind<>D.kind))")) {
                    throw new SyncFailure();
                }
                $changed = 0 === $generation || true === $db->fetchOne('SELECT EXISTS (
                    SELECT 1 FROM content_document D FULL JOIN content_incoming I ON I.id=D.id
                    WHERE D.id IS NULL OR I.id IS NULL OR D.document IS DISTINCT FROM I.document)');
                if ($changed) {
                    ++$generation;
                    // Booking locks exactly these event rows before checking known conditions.
                    $this->timeout($snapshot);
                    $rows = $db->executeQuery("SELECT id FROM content_document WHERE kind='event' ORDER BY id FOR UPDATE");
                    while (false !== $rows->fetchOne()) {
                        $snapshot->remainingMilliseconds();
                    }
                    $this->timeout($snapshot);
                    $db->executeStatement("INSERT INTO content_outbox (generation,event_id,previous_start,new_start)
                        SELECT ?,D.id,(D.document->>'startsAt')::timestamptz,(I.document->>'startsAt')::timestamptz
                        FROM content_document D INNER JOIN content_incoming I ON I.id=D.id WHERE D.kind='event'
                        AND (D.document->>'startsAt')::timestamptz <> (I.document->>'startsAt')::timestamptz", [$generation]);
                    $this->timeout($snapshot);
                    $db->executeStatement('INSERT INTO content_document (id,kind,generation,document)
                        SELECT id,kind,?,document FROM content_incoming ORDER BY id
                        ON CONFLICT (id) DO UPDATE SET generation=EXCLUDED.generation,document=EXCLUDED.document', [$generation]);
                    $this->timeout($snapshot);
                    $db->executeStatement('DELETE FROM content_document WHERE generation <> ?', [$generation]);
                }
            }
            $this->timeout($snapshot);
            $db->executeStatement('UPDATE content_sync_state SET generation=?,checksum=?,snapshot_id=?,source_created_at=?,last_success_at=CURRENT_TIMESTAMP WHERE id=1',
                [$generation, $snapshot->checksum, $snapshot->snapshotId, $snapshot->createdAt]);
            $lease->assertOwner($db);
            $snapshot->remainingMilliseconds();

            return $changed;
        });
    }

    /** @param list<array<string, mixed>> $documents */
    private function stage(array $documents, VerifiedSnapshot $snapshot): void
    {
        $params = [];
        foreach ($documents as $document) {
            array_push($params, SnapshotSchema::uuid($document['id']), SnapshotSchema::text($document['kind']), json_encode($document, JSON_THROW_ON_ERROR));
        }
        $this->timeout($snapshot);
        $this->connection->executeStatement('INSERT INTO content_incoming (id,kind,document) VALUES '.implode(',', array_fill(0, count($documents), '(?,?,?)')), $params);
    }

    private function timeout(VerifiedSnapshot $snapshot): void
    {
        $this->connection->fetchOne("SELECT set_config('statement_timeout', ?, true)", [(string) min(3000, $snapshot->remainingMilliseconds())]);
    }

    private static function generation(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value) || strlen((string) $value) > 18) {
            throw new SyncFailure('storage_unavailable');
        }

        return (int) $value;
    }
}
