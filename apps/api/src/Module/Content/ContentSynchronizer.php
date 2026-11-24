<?php

declare(strict_types=1);

namespace App\Module\Content;

use Doctrine\DBAL\Connection;

final readonly class ContentSynchronizer
{
    public function __construct(private Connection $connection, private SnapshotConsumer $consumer, private SnapshotStore $store)
    {
    }

    public function once(): string
    {
        $started = hrtime(true);
        $lease = SyncLease::acquire($this->connection);
        if (null === $lease) {
            return 'busy';
        }
        try {
            $this->connection->executeStatement("UPDATE content_sync_state SET last_attempt_at=CURRENT_TIMESTAMP, result='running' WHERE id=1");
            try {
                $snapshot = $this->consumer->load();
                $lease->assertOwner($this->connection);
                $result = $this->store->apply($snapshot, $lease) ? 'applied' : 'unchanged';
            } catch (SyncFailure $failure) {
                $result = $failure->reason;
            } catch (\Throwable) {
                $result = 'storage_unavailable';
            }
            $lease->assertOwner($this->connection);
            $this->connection->executeStatement('UPDATE content_sync_state SET result=?,duration_ms=? WHERE id=1',
                [$result, (int) min(2147483647, (hrtime(true) - $started) / 1e6)]);

            return $result;
        } finally {
            $lease->release();
        }
    }
}
