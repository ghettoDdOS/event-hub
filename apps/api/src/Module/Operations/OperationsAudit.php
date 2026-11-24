<?php

declare(strict_types=1);

namespace App\Module\Operations;

use Doctrine\DBAL\Connection;

final readonly class OperationsAudit
{
    public function __construct(private Connection $db)
    {
    }

    public function append(?string $actorAccountId, string $targetId, string $action, string $subject, string $result, string $requestId): void
    {
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('Audit must commit with the operation.');
        }
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO public.operations_audit (actor_account_id, target_id, action, subject, result, request_id)
            VALUES (?, ?, ?, ?, ?, ?)
            SQL, [$actorAccountId, $targetId, $action, $subject, $result, $requestId]);
    }
}
