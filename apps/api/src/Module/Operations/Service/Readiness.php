<?php

declare(strict_types=1);

namespace App\Module\Operations\Service;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\DependencyFactory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection as AmqpConnection;

final readonly class Readiness
{
    public function __construct(
        private Connection $database,
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private DependencyFactory $migrations,
        #[Autowire('%env(MESSENGER_TRANSPORT_DSN)%')]
        private string $brokerDsn,
    ) {
    }

    public function isReady(): bool
    {
        try {
            $this->database->executeStatement("SET statement_timeout = '3s'");
            $this->database->executeStatement("SET lock_timeout = '1s'");
            $this->database->fetchOne('SELECT 1');
            $executed = $this->database->fetchFirstColumn('SELECT version FROM doctrine_migration_versions');
            foreach ($this->migrations->getMigrationRepository()->getMigrations()->getItems() as $migration) {
                if (!in_array((string) $migration->getVersion(), $executed, true)) {
                    return false;
                }
            }
            $broker = AmqpConnection::fromDsn($this->brokerDsn, [
                'connect_timeout' => 2,
                'read_timeout' => 2,
                'write_timeout' => 2,
            ]);
            $connection = $broker->channel()->getConnection();
            $ready = $connection->isConnected();
            $connection->disconnect();

            return $ready;
        } catch (\Throwable) {
            return false;
        }
    }
}
