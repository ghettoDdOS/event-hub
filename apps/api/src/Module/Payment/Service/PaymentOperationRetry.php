<?php

declare(strict_types=1);

namespace App\Module\Payment\Service;

use App\Module\Background\Repository\Outbox;
use Doctrine\DBAL\Connection;

final readonly class PaymentOperationRetry
{
    public function __construct(private Connection $db, private Outbox $outbox)
    {
    }

    /** @return array{type: 'payment.create'|'payment.refund', retryId: ?string}|null */
    public function schedule(string $operationId): ?array
    {
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('An operator retry must commit with its audit.');
        }
        $payment = $this->db->fetchAssociative(<<<'SQL'
            SELECT p.stage, o.status = 'held' AND o.hold_expires_at > clock_timestamp() AS payable
            FROM public.payment_creation p JOIN public.booking_order o ON o.id = p.order_id
            WHERE p.id = ? FOR UPDATE OF p
            SQL, [$operationId]);
        if (false !== $payment) {
            $eligible = 'started' === $payment['stage'] || ('planned' === $payment['stage'] && true === $payment['payable']);

            return ['type' => 'payment.create', 'retryId' => $eligible
                ? $this->outbox->repeatFailed(CreatePayment::QUEUE, 'payment-create:'.$operationId) : null];
        }

        $stage = $this->db->fetchOne('SELECT stage FROM public.payment_refund WHERE id = ? FOR UPDATE', [$operationId]);
        if (false === $stage) {
            return null;
        }

        return ['type' => 'payment.refund', 'retryId' => \in_array($stage, ['planned', 'started'], true)
            ? $this->outbox->repeatFailed(CreatePayment::QUEUE, 'payment-refund:'.$operationId) : null];
    }
}
