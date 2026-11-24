<?php

declare(strict_types=1);

namespace App\Module\Payment\Service;

use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use App\Module\Booking\Service\BookingLifecycleNotices;
use App\Module\Booking\Service\BookingPayments;
use App\Module\Content\KnownConditions;
use App\Module\Content\UnknownEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;

final readonly class ApplyPaymentState
{
    public function __construct(
        private Connection $db,
        private BookingPayments $booking,
        private Delivery $delivery,
        private PaymentRefundIntent $refunds,
        private BookingLifecycleNotices $notices,
    ) {
    }

    /** @param array{status: 'pending'|'succeeded'|'canceled', redirect: ?string} $verified */
    public function apply(string $orderId, string $providerId, DeliveryClaim $claim, array $verified): ?DeliveryError
    {
        try {
            return $this->booking->withLockedOrder($orderId, function (KnownConditions $event) use ($orderId, $providerId, $claim, $verified): ?DeliveryError {
                if (!$this->delivery->lockCurrentClaim($claim)) {
                    return null;
                }
                $current = $this->db->fetchAssociative(<<<'SQL'
                    SELECT id, provider_status FROM public.payment_creation
                    WHERE order_id = ? AND provider_id = ? AND stage IN ('started', 'verified')
                    SQL, [$orderId, $providerId]);
                if (false === $current || !\is_string($current['id'])) {
                    return DeliveryError::OutcomeUnknown;
                }
                $oldStatus = $current['provider_status'];
                $status = $verified['status'];
                if (('succeeded' === $oldStatus && 'succeeded' !== $status) || ('canceled' === $oldStatus && 'pending' === $status)) {
                    return DeliveryError::OutcomeUnknown;
                }
                $bookingState = $this->booking->state($orderId);
                $this->delivery->complete($claim, function () use ($current, $orderId, $bookingState, $verified, $status, $oldStatus, $event): void {
                    $compensate = null;
                    if ('succeeded' === $status && 'succeeded' !== $oldStatus) {
                        switch ($bookingState) {
                            case 'held':
                                $this->booking->confirmHeldOrder($orderId);
                                $this->notices->confirmed($orderId);
                                break;
                            case 'expired':
                                $compensate = $this->booking->restoreExpiredOrder($orderId, $event);
                                if (null === $compensate) {
                                    $this->notices->confirmed($orderId);
                                }
                                break;
                            case 'cancelled':
                                $compensate = 'cancelled';
                                break;
                            default:
                                throw new \UnexpectedValueException('Invalid order state for a first successful payment.');
                        }
                    }
                    $redirect = null !== $verified['redirect'] && $this->booking->hasPayableHold($orderId) ? $verified['redirect'] : null;
                    $this->db->executeStatement(<<<'SQL'
                        UPDATE public.payment_creation SET stage = 'verified', provider_status = ?, redirect_url = ?
                        WHERE id = ?
                        SQL, [$status, $redirect, $current['id']]);
                    if (null !== $compensate) {
                        $this->refunds->reserveCompensation($orderId);
                        $this->notices->compensation($orderId, $compensate);
                    }
                });

                return null;
            });
        } catch (UnknownEvent|DriverException) {
            return DeliveryError::Retryable;
        }
    }
}
