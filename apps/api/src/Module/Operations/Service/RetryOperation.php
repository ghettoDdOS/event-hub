<?php

declare(strict_types=1);

namespace App\Module\Operations\Service;

use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Operations\OperationsAudit;
use App\Module\Payment\Service\PaymentOperationRetry;
use Doctrine\DBAL\Connection;

final readonly class RetryOperation
{
    private const string OPERATION = 'finance.retry';

    public function __construct(
        private Connection $db,
        private AccountAccess $accounts,
        private OperationsAudit $audit,
        private PaymentOperationRetry $payment,
    ) {
    }

    /** @return array{operationId: string, retryId: string, status: 'accepted'} */
    public function accept(AccountPrincipal $actor, string $id, #[\SensitiveParameter] string $key, string $requestId): array
    {
        if (1 !== preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $id)) {
            throw new RetryRejected('INVALID_OPERATION_ID');
        }
        if (1 !== preg_match('/\A[A-Za-z0-9._~-]{1,128}\z/', $key)) {
            throw new RetryRejected('INVALID_IDEMPOTENCY_KEY');
        }
        $id = strtolower($id);

        return $this->db->transactional(function () use ($actor, $id, $key, $requestId): array {
            $this->db->executeStatement("SET LOCAL lock_timeout = '2s'");
            $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");
            if (null === $this->accounts->lockCurrentAccount($actor)
                || !\in_array('ROLE_ADMIN', $this->accounts->current($actor->id, $actor->credentialVersion)?->getRoles() ?? [], true)) {
                throw new RetryRejected('ADMIN_REQUIRED');
            }

            $params = [$actor->id, self::OPERATION, $key];
            $digest = hash('sha256', $id);
            $receipt = $this->db->fetchAssociative(<<<'SQL'
                SELECT encode(request_digest, 'hex') AS digest, result_id FROM public.command_receipt
                WHERE actor_id = ? AND operation = ? AND idempotency_key = ?
                SQL, $params);
            if (false !== $receipt) {
                if ($digest !== $receipt['digest']) {
                    throw new RetryRejected('IDEMPOTENCY_KEY_REUSED');
                }
                $retry = $receipt['result_id'];
                if (!\is_string($retry)) {
                    throw new \UnexpectedValueException('Invalid retry receipt.');
                }

                return ['operationId' => $id, 'retryId' => $retry, 'status' => 'accepted'];
            }

            $operation = $this->payment->schedule($id) ?? throw new RetryRejected('OPERATION_NOT_FOUND');
            $retry = $operation['retryId'] ?? throw new RetryRejected('OPERATION_NOT_RETRYABLE');
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO public.command_receipt (actor_id, operation, idempotency_key, request_digest, result_id, result_status)
                VALUES (?, ?, ?, decode(?, 'hex'), ?, 202)
                SQL, [...$params, $digest, $retry]);
            $this->audit->append($actor->id, $id, self::OPERATION, $operation['type'], 'accepted', $requestId);

            return ['operationId' => $id, 'retryId' => $retry, 'status' => 'accepted'];
        });
    }
}
