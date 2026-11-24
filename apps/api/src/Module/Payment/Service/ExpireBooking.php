<?php

declare(strict_types=1);

namespace App\Module\Payment\Service;

use App\Integration\Payment\GatewayPayments;
use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use App\Module\Booking\Service\BookingLifecycleNotices;
use App\Module\Booking\Service\BookingPayments;
use App\Module\Content\KnownConditions;
use App\Module\Content\UnknownEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class ExpireBooking
{
    public const string QUEUE = 'expiry';

    public function __construct(
        private Connection $db,
        private Delivery $delivery,
        private BookingPayments $booking,
        private GatewayPayments $gateway,
        private ApplyPaymentState $transitions,
        private BookingLifecycleNotices $notices,
        private RequestStack $requests,
    ) {
    }

    /** @return array<string, \Closure(BackgroundMessage, DeliveryClaim): ?DeliveryError> */
    public function handlers(): array
    {
        return ['booking.expire:1' => $this->handle(...)];
    }

    public function handle(BackgroundMessage $message, DeliveryClaim $claim): ?DeliveryError
    {
        if ($this->db->isTransactionActive() || null !== $this->requests->getMainRequest() || \PHP_SESSION_ACTIVE === session_status()) {
            throw new \LogicException('Expiry lookup must be session-free and outside the business transaction.');
        }
        if (self::QUEUE !== $claim->consumer || $claim->intentId !== $message->intentId
            || 'booking.expire' !== $message->type || 1 !== $message->schemaVersion
            || false === $this->db->fetchOne(<<<'SQL'
                SELECT 1 FROM public.background_outbox WHERE id = ? AND message_type = 'booking.expire'
                AND schema_version = 1 AND reference_id = ?
                SQL, [$message->intentId, $message->referenceId])) {
            return DeliveryError::Permanent;
        }
        if (!$this->delivery->ownsClaim($claim)) {
            return null;
        }

        $orderId = $message->referenceId;
        if ($this->booking->expiryDue($orderId)) {
            $payment = $this->db->fetchAssociative('SELECT provider_id, amount_minor FROM public.payment_creation WHERE order_id = ?', [$orderId]);
            if (false !== $payment && \is_string($payment['provider_id']) && \is_int($payment['amount_minor'])) {
                $verified = $this->gateway->current($payment['provider_id'], $orderId, $payment['amount_minor']);
                if ('succeeded' === ($verified['status'] ?? null)) {
                    return $this->transitions->apply($orderId, $payment['provider_id'], $claim, $verified);
                }
            }
        }

        try {
            return $this->booking->withLockedOrder($orderId, function (KnownConditions $event) use ($orderId, $claim): ?DeliveryError {
                $state = $this->booking->state($orderId);
                if ('held' === $state && !$this->booking->expiryDue($orderId)) {
                    return DeliveryError::Retryable;
                }
                $this->delivery->complete($claim, function () use ($event, $state, $orderId): void {
                    if ('held' === $state) {
                        $this->booking->expireHeldOrder($orderId, $event->generation);
                        $this->notices->expired($orderId);
                    }
                });

                return null;
            });
        } catch (UnknownEvent|DriverException) {
            return DeliveryError::Retryable;
        }
    }
}
