<?php

declare(strict_types=1);

namespace App\Module\Content;

use Doctrine\DBAL\Connection;

final class SyncLease
{
    private bool $released = false;

    private function __construct(private readonly Connection $connection, private readonly mixed $native)
    {
    }

    public static function acquire(Connection $connection): ?self
    {
        if ($connection->isTransactionActive()) {
            throw new SyncFailure('transaction_active');
        }
        // Reentrant session locks stack in PostgreSQL. Never acquire a second reference.
        if (true === $connection->fetchOne(self::ownerQuery())
            || true !== $connection->fetchOne('SELECT pg_try_advisory_lock(1162363720, 1)')) {
            return null;
        }

        return new self($connection, $connection->getNativeConnection());
    }

    public function assertOwner(Connection $connection): void
    {
        if ($this->released || $connection !== $this->connection || $connection->getNativeConnection() !== $this->native
            || true !== $connection->fetchOne(self::ownerQuery())) {
            throw new SyncFailure('lock_lost');
        }
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        if ($this->connection->isConnected() && $this->connection->getNativeConnection() === $this->native) {
            try {
                $this->connection->fetchOne('SELECT pg_advisory_unlock(1162363720, 1)');
            } catch (\Throwable) {
                $this->connection->close();
            }
        }
    }

    private static function ownerQuery(): string
    {
        return "SELECT EXISTS (SELECT 1 FROM pg_locks WHERE locktype='advisory' AND pid=pg_backend_pid()
            AND database=(SELECT oid FROM pg_database WHERE datname=current_database())
            AND classid=1162363720 AND objid=1 AND objsubid=2 AND granted)";
    }
}
