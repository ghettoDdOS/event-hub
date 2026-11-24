<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;
use Bitrix\Main\DB\SqlQueryException;

final class ContentLock
{
    private static ?int $session = null;

    public static function acquire(int $timeout = 5): void
    {
        try {
            $connection = self::connection();
            $session = (int) $connection->getResource()->thread_id;
            $name = self::name($connection);
            if (self::$session !== null) {
                $owner = $connection->query("SELECT IS_USED_LOCK('$name') AS OWNER")->fetch();
                if (self::$session !== $session || (int) ($owner['OWNER'] ?? 0) !== $session) {
                    throw new \DomainException('Content lock connection ownership was lost; restart the unit of work');
                }

                return;
            }
            if ($timeout < 0 || $timeout > 5) {
                throw new \DomainException('Content lock wait must be bounded');
            }
            self::assertIdle($connection);
            $lock = $connection->query("SELECT GET_LOCK('$name', $timeout) AS ACQUIRED")->fetch();
            if ((string) ($lock['ACQUIRED'] ?? '') !== '1') {
                throw new \DomainException('Content is busy; retry the complete operation');
            }
            self::$session = $session;
        } catch (\DomainException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new \DomainException('Cannot verify content lock; no write is permitted');
        }
    }

    public static function finish(): void
    {
        if (self::$session === null) {
            return;
        }
        self::acquire();
        $connection = self::connection();
        self::requireIdle();
        // Closing the actual nonpersistent session, not an after-event unlock, ends ownership.
        try {
            $connection->disconnect();
        } catch (\Throwable $error) {
            throw new \DomainException('Cannot close the content lock connection');
        }
        self::$session = null;
    }

    public static function requireIdle(): void
    {
        try {
            self::assertIdle(self::connection());
        } catch (\DomainException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new \DomainException('Cannot determine content transaction state; no write is permitted');
        }
    }

    private static function connection(): MysqliConnection
    {
        $connection = Application::getConnection();
        if (!$connection instanceof MysqliConnection || $connection->isPersistent()) {
            throw new \DomainException('Content writes require the supported nonpersistent CMS connection');
        }

        return $connection;
    }

    private static function name(MysqliConnection $connection): string
    {
        return 'eventhub.content.' . substr(hash('sha256', $connection->getDatabase()), 0, 40);
    }

    private static function assertIdle(MysqliConnection $connection): void
    {
        if ((string) $connection->query('SELECT @@autocommit AS ENABLED')->fetch()['ENABLED'] !== '1') {
            throw new \DomainException('Acquire the content lock before beginning a transaction');
        }
        $savepoint = 'eh_probe_' . bin2hex(random_bytes(16));
        $connection->queryExecute("SAVEPOINT $savepoint");
        try {
            $connection->queryExecute("RELEASE SAVEPOINT $savepoint");
        } catch (SqlQueryException $error) {
            if ($connection->getErrorCode() === 1305) {
                return;
            }
            throw new \DomainException('Cannot determine content transaction state; no write is permitted');
        }
        throw new \DomainException('Acquire the content lock before beginning a transaction');
    }
}
