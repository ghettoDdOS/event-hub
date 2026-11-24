<?php

declare(strict_types=1);

namespace App\Module\Payment\Service;

use App\Module\Background\Repository\Outbox;
use Doctrine\DBAL\Connection;

final readonly class PaymentRefundIntent
{
    public function __construct(private Connection $db, private Outbox $outbox)
    {
    }

    public function reserveCompensation(string $orderId): void
    {
        $this->reserve($orderId, 'compensation', $orderId, null);
    }

    /** @param non-empty-list<string> $places */
    public function reserveCancellation(string $orderId, string $cancellationId, array $places): void
    {
        $this->reserve($orderId, 'cancellation', $cancellationId, $places);
    }

    public function awaitingPaymentResolution(string $orderId): bool
    {
        return false !== $this->db->fetchOne(<<<'SQL'
            SELECT 1 FROM public.payment_creation WHERE order_id = ?
              AND (stage = 'started' OR (stage = 'verified' AND provider_status = 'pending'))
            SQL, [$orderId]);
    }

    /** @param non-empty-list<string>|null $ids */
    private function reserve(string $orderId, string $reason, string $causeId, ?array $ids): void
    {
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('Refund allowance requires the event transaction.');
        }
        $payment = $this->db->fetchAssociative(<<<'SQL'
            SELECT id, provider_id, amount_minor FROM public.payment_creation
            WHERE order_id = ? AND stage = 'verified' AND provider_status = 'succeeded'
            FOR UPDATE
            SQL, [$orderId]);
        if (false === $payment || !\is_string($payment['id']) || !\is_string($payment['provider_id']) || !\is_int($payment['amount_minor'])) {
            throw new \UnexpectedValueException('Refund requires a verified payment.');
        }
        $params = [$orderId];
        $filter = '';
        if (null !== $ids) {
            $filter = " AND status = 'cancelled' AND id IN (".implode(',', array_fill(0, \count($ids), '?')).')';
            $params = [...$params, ...$ids];
        }
        $places = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT id, unit_price_minor FROM public.booking_registration
            WHERE order_id = ? AND status IN ('expired', 'cancelled')
            SQL.$filter, $params);
        $amount = 0;
        foreach ($places as $place) {
            if (!\is_string($place['id']) || !\is_int($place['unit_price_minor'])) {
                throw new \UnexpectedValueException('Invalid refund allocation.');
            }
            $amount += $place['unit_price_minor'];
        }
        if ($amount < 1 || (null === $ids ? $payment['amount_minor'] !== $amount : \count($places) !== \count($ids))) {
            throw new \UnexpectedValueException('Refund requires matching released places.');
        }
        $reserved = $this->db->fetchOne('SELECT COALESCE(SUM(amount_minor), 0)::BIGINT FROM public.payment_refund WHERE payment_id = ?', [$payment['id']]);
        if (!\is_int($reserved) || $reserved > $payment['amount_minor'] - $amount) {
            throw new \UnexpectedValueException('Refund exceeds the original payment allowance.');
        }
        $body = json_encode([
            'payment_id' => $payment['provider_id'],
            'amount' => ['value' => sprintf('%d.%02d', intdiv($amount, 100), $amount % 100), 'currency' => 'RUB'],
        ], \JSON_THROW_ON_ERROR);
        $id = $this->db->fetchOne(<<<'SQL'
            INSERT INTO public.payment_refund
                (payment_id, provider_payment_id, reason, cause_id, amount_minor, request_bytes, request_hash)
            VALUES (?, ?, ?, ?, ?, convert_to(?, 'UTF8'), decode(?, 'hex'))
            RETURNING id
            SQL, [$payment['id'], $payment['provider_id'], $reason, $causeId, $amount, $body, hash('sha256', $body)]);
        if (!\is_string($id)) {
            throw new \UnexpectedValueException('Invalid refund operation ID.');
        }
        foreach ($places as $place) {
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO public.payment_refund_allocation (registration_id, refund_id, amount_minor) VALUES (?, ?, ?)
                SQL, [$place['id'], $id, $place['unit_price_minor']]);
        }
        $this->outbox->append('payment-refund:'.$id, 'payment.refund', 1, $id);
    }
}
