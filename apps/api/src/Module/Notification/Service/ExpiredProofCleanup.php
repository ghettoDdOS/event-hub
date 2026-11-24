<?php

declare(strict_types=1);

namespace App\Module\Notification\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class ExpiredProofCleanup
{
    public function __construct(private Connection $connection)
    {
    }

    public function run(int $limit = 100): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Invalid proof cleanup batch size.');
        }
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Proof cleanup requires its own transaction.');
        }

        return (int) $this->connection->executeStatement(<<<'SQL'
            WITH expired AS (
                SELECT id FROM public.notification_delivery
                WHERE proof_expires_at <= statement_timestamp()
                ORDER BY proof_expires_at, id LIMIT :batch FOR UPDATE SKIP LOCKED
            )
            UPDATE public.notification_delivery AS notice
            SET stage = 'expired', updated_at = statement_timestamp(),
                proof_ciphertext = NULL, proof_key_id = NULL, proof_expires_at = NULL
            FROM expired WHERE notice.id = expired.id
            SQL, ['batch' => $limit], ['batch' => ParameterType::INTEGER]);
    }
}
