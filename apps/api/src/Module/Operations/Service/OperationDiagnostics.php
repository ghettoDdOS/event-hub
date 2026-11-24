<?php

declare(strict_types=1);

namespace App\Module\Operations\Service;

use App\Module\Background\BackgroundDiagnostics;
use App\Module\Payment\PaymentDiagnostics;
use Doctrine\DBAL\Connection;

final readonly class OperationDiagnostics
{
    public function __construct(private Connection $db, private PaymentDiagnostics $payments, private BackgroundDiagnostics $background)
    {
    }

    /** @return array<string, mixed>|null */
    public function read(string $id): ?array
    {
        return $this->db->transactional(function () use ($id): ?array {
            $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $this->db->executeStatement("SET LOCAL statement_timeout = '2s'");
            $operation = $this->payments->operation($id);
            if (null === $operation) {
                return null;
            }
            $history = $this->background->recentFinancialDeliveries($operation['kind'], $id);

            return [
                'operationId' => $id,
                ...$operation,
                'code' => $history[0]['code'] ?? null,
                'history' => \array_slice($history, 0, 20),
                'historyTruncated' => \count($history) > 20,
            ];
        });
    }
}
