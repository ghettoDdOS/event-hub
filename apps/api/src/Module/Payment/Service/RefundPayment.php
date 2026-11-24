<?php

declare(strict_types=1);

namespace App\Module\Payment\Service;

use App\Integration\Payment\GatewayPayments;
use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use App\Module\Booking\Service\BookingLifecycleNotices;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class RefundPayment
{
    public function __construct(
        private Connection $db,
        private Delivery $delivery,
        private GatewayPayments $gateway,
        private BookingLifecycleNotices $notices,
        private RequestStack $requests,
    ) {
    }

    /** @return array<string, \Closure(BackgroundMessage, DeliveryClaim): ?DeliveryError> */
    public function handlers(): array
    {
        return ['payment.refund:1' => $this->handle(...)];
    }

    public function handle(BackgroundMessage $message, DeliveryClaim $claim): ?DeliveryError
    {
        $this->assertWorker();
        if (CreatePayment::QUEUE !== $claim->consumer || $claim->intentId !== $message->intentId
            || 'payment.refund' !== $message->type || 1 !== $message->schemaVersion) {
            return DeliveryError::Permanent;
        }
        if (!$this->delivery->ownsClaim($claim)) {
            return null;
        }
        $id = $message->referenceId;
        try {
            $row = $this->db->fetchAssociative(<<<'SQL'
                SELECT f.stage, f.provider_payment_id, f.provider_refund_id, f.provider_key, f.amount_minor,
                    convert_from(f.request_bytes, 'UTF8') AS body
                FROM public.payment_refund f JOIN public.background_outbox o ON o.reference_id = f.id
                WHERE f.id = ? AND o.id = ? AND o.message_type = 'payment.refund' AND o.schema_version = 1
                SQL, [$id, $message->intentId]);
            if (false === $row || !\is_string($row['provider_payment_id']) || !\is_string($row['provider_key'])
                || !\is_string($row['body']) || !\is_int($row['amount_minor'])
                || (null !== $row['provider_refund_id'] && !\is_string($row['provider_refund_id']))) {
                return DeliveryError::Permanent;
            }
            $paymentId = $row['provider_payment_id'];
            $amount = $row['amount_minor'];
            $refundId = $row['provider_refund_id'];
            if ('succeeded' === $row['stage'] && null !== $refundId) {
                $this->complete($id, $refundId, $claim);

                return null;
            }
            if (!$this->gateway->configured()) {
                return 'planned' === $row['stage'] ? DeliveryError::Retryable : DeliveryError::OutcomeUnknown;
            }
            if ('planned' === $row['stage']) {
                $started = $this->db->transactional(fn (): bool => $this->delivery->lockCurrentClaim($claim)
                    && 1 === $this->db->executeStatement("UPDATE public.payment_refund SET stage = 'started' WHERE id = ? AND stage = 'planned'", [$id]));
                if (!$started) {
                    return null;
                }
            }
            if (!$this->delivery->ownsClaim($claim)) {
                return null;
            }
            if (null === $refundId) {
                // The POST response may be a replay snapshot; use it only to bind the refund ID.
                $refundId = $this->gateway->createRefund($row['provider_key'], $row['body'], $paymentId, $amount);
                if (null === $refundId) {
                    return DeliveryError::OutcomeUnknown;
                }
                $bound = $this->db->transactional(fn (): bool => $this->delivery->lockCurrentClaim($claim)
                    && 1 === $this->db->executeStatement(<<<'SQL'
                        UPDATE public.payment_refund SET provider_refund_id = ?
                        WHERE id = ? AND stage = 'started' AND provider_refund_id IS NULL
                        SQL, [$refundId, $id]));
                if (!$bound) {
                    return null;
                }
            }
            if (!$this->delivery->ownsClaim($claim)) {
                return null;
            }

            if (!$this->gateway->verifiedRefund($refundId, $paymentId, $amount)) {
                return DeliveryError::OutcomeUnknown;
            }
            $this->complete($id, $refundId, $claim);

            return null;
        } catch (UniqueConstraintViolationException) {
            return DeliveryError::OutcomeUnknown;
        } catch (DriverException) {
            return DeliveryError::Retryable;
        }
    }

    /** @param array<mixed> $notification */
    public function reconcile(array $notification, string $refundId, DeliveryClaim $claim): ?DeliveryError
    {
        $this->assertWorker();
        try {
            $row = $this->db->fetchAssociative('SELECT id, stage, provider_payment_id, amount_minor
                FROM public.payment_refund WHERE provider_refund_id = ?', [$refundId]);
            if (false === $row) {
                return DeliveryError::OutcomeUnknown;
            }
            if (!\is_string($row['id']) || !\is_string($row['provider_payment_id']) || !\is_int($row['amount_minor'])
                || $refundId !== GatewayPayments::matchingRefundId($notification, $row['provider_payment_id'], $row['amount_minor'])) {
                return DeliveryError::Permanent;
            }
            if ('succeeded' !== $row['stage'] && !$this->gateway->verifiedRefund($refundId, $row['provider_payment_id'], $row['amount_minor'])) {
                return DeliveryError::OutcomeUnknown;
            }

            $this->complete($row['id'], $refundId, $claim);

            return null;
        } catch (DriverException) {
            return DeliveryError::Retryable;
        }
    }

    private function complete(string $id, string $refundId, DeliveryClaim $claim): void
    {
        $this->db->transactional(function () use ($id, $refundId, $claim): void {
            $this->delivery->complete($claim, function () use ($id, $refundId): void {
                $paymentId = $this->db->fetchOne(<<<'SQL'
                    UPDATE public.payment_refund SET stage = 'succeeded', succeeded_at = clock_timestamp()
                    WHERE id = ? AND provider_refund_id = ? AND stage = 'started'
                    RETURNING payment_id
                    SQL, [$id, $refundId]);
                if (false === $paymentId) {
                    return;
                }
                $orderId = $this->db->fetchOne('SELECT order_id FROM public.payment_creation WHERE id = ?', [$paymentId]);
                if (!\is_string($orderId)) {
                    throw new \UnexpectedValueException('Missing refund order.');
                }
                $this->notices->refundSucceeded($orderId, $id);
            });
        });
    }

    private function assertWorker(): void
    {
        if ($this->db->isTransactionActive() || null !== $this->requests->getMainRequest() || \PHP_SESSION_ACTIVE === session_status()) {
            throw new \LogicException('Refunds require a session-free worker outside a business transaction.');
        }
    }
}
