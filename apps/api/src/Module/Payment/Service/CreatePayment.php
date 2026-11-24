<?php

declare(strict_types=1);

namespace App\Module\Payment\Service;

use App\Integration\Payment\GatewayPayments;
use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use App\Module\Booking\Service\BookingPayments;
use App\Module\Content\UnknownEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class CreatePayment
{
    public const string QUEUE = 'payment';

    public function __construct(
        private Connection $db,
        private Delivery $delivery,
        private BookingPayments $booking,
        private GatewayPayments $gateway,
        private RequestStack $requests,
        private ApplyPaymentState $transitions,
    ) {
    }

    /** @return array<string, \Closure(BackgroundMessage, DeliveryClaim): ?DeliveryError> */
    public function handlers(): array
    {
        return ['payment.create:1' => $this->handle(...)];
    }

    public function handle(BackgroundMessage $message, DeliveryClaim $claim): ?DeliveryError
    {
        if ($this->db->isTransactionActive() || null !== $this->requests->getMainRequest() || \PHP_SESSION_ACTIVE === session_status()) {
            throw new \LogicException('Payment creation requires a session-free worker outside a business transaction.');
        }
        if (self::QUEUE !== $claim->consumer || $claim->intentId !== $message->intentId
            || 'payment.create' !== $message->type || 1 !== $message->schemaVersion) {
            return DeliveryError::Permanent;
        }

        $id = $message->referenceId;
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT p.stage, p.order_id, p.provider_key, p.provider_id, p.amount_minor, convert_from(p.request_bytes, 'UTF8') AS body
            FROM public.payment_creation p JOIN public.background_outbox o ON o.reference_id = p.id
            WHERE p.id = ? AND o.id = ? AND o.message_type = 'payment.create' AND o.schema_version = 1
            SQL, [$id, $message->intentId]);
        if (false === $row || !\is_string($row['stage']) || !\is_string($row['order_id'])
            || !\is_string($row['provider_key']) || !\is_int($row['amount_minor']) || !\is_string($row['body'])
            || (null !== $row['provider_id'] && !\is_string($row['provider_id']))) {
            return DeliveryError::Permanent;
        }
        if (\in_array($row['stage'], ['verified', 'skipped'], true)) {
            $this->db->transactional(fn (): bool => $this->delivery->complete($claim, static function (): void {}));

            return null;
        }
        if ('planned' === $row['stage']) {
            try {
                $start = $this->begin($id, $row['order_id'], $claim);
            } catch (UnknownEvent|DriverException) {
                return DeliveryError::Retryable;
            }
            if ('unconfigured' === $start) {
                return DeliveryError::Retryable;
            }
            if ('started' !== $start) {
                return null;
            }
        }
        if (!$this->delivery->ownsClaim($claim)) {
            return null;
        }

        $providerId = $row['provider_id'];
        if (null === $providerId) {
            // Retry may replay a creation snapshot. Only its identity is used.
            $providerId = $this->gateway->create($row['provider_key'], $row['body'], $row['order_id'], $row['amount_minor']);
            if (null === $providerId) {
                return DeliveryError::OutcomeUnknown;
            }
            try {
                if (!$this->bindProvider($claim, $id, $providerId)) {
                    return null;
                }
            } catch (UniqueConstraintViolationException) {
                return DeliveryError::OutcomeUnknown;
            }
        }
        if (!$this->delivery->ownsClaim($claim)) {
            return null;
        }
        $current = $this->gateway->current($providerId, $row['order_id'], $row['amount_minor']);

        return null === $current ? DeliveryError::OutcomeUnknown : $this->transitions->apply($row['order_id'], $providerId, $claim, $current);
    }

    private function begin(string $id, string $orderId, DeliveryClaim $claim): string
    {
        return $this->booking->withLockedOrder($orderId, function () use ($id, $orderId, $claim): string {
            if (!$this->delivery->lockCurrentClaim($claim)) {
                return 'stale';
            }
            if (!$this->booking->hasPayableHold($orderId)) {
                $this->delivery->complete($claim, function () use ($id): void {
                    $this->db->executeStatement("UPDATE public.payment_creation SET stage = 'skipped' WHERE id = ? AND stage = 'planned'", [$id]);
                });

                return 'skipped';
            }
            if (!$this->gateway->configured()) {
                return 'unconfigured';
            }

            return 1 === $this->db->executeStatement("UPDATE public.payment_creation SET stage = 'started' WHERE id = ? AND stage = 'planned'", [$id])
                ? 'started' : 'stale';
        });
    }

    private function bindProvider(DeliveryClaim $claim, string $id, string $providerId): bool
    {
        return $this->db->transactional(fn (): bool => $this->delivery->lockCurrentClaim($claim)
            && 1 === $this->db->executeStatement(<<<'SQL'
                UPDATE public.payment_creation SET provider_id = ?
                WHERE id = ? AND stage = 'started' AND provider_id IS NULL
                SQL, [$providerId, $id]));
    }
}
