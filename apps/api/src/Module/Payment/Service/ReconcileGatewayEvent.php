<?php

declare(strict_types=1);

namespace App\Module\Payment\Service;

use App\Integration\Payment\GatewayPayments;
use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use App\Module\Payment\GatewayNotification;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class ReconcileGatewayEvent
{
    public function __construct(
        private Connection $db,
        private Delivery $delivery,
        private GatewayPayments $gateway,
        private ApplyPaymentState $transitions,
        private RefundPayment $refunds,
        private RequestStack $requests,
    ) {
    }

    /** @return array<string, \Closure(BackgroundMessage, DeliveryClaim): ?DeliveryError> */
    public function handlers(): array
    {
        return ['payment.gateway_event:1' => $this->handle(...)];
    }

    public function handle(BackgroundMessage $message, DeliveryClaim $claim): ?DeliveryError
    {
        if ($this->db->isTransactionActive() || null !== $this->requests->getMainRequest() || \PHP_SESSION_ACTIVE === session_status()) {
            throw new \LogicException('Gateway reconciliation must be session-free and outside a business transaction.');
        }
        if (CreatePayment::QUEUE !== $claim->consumer || $claim->intentId !== $message->intentId
            || 'payment.gateway_event' !== $message->type || 1 !== $message->schemaVersion) {
            return DeliveryError::Permanent;
        }
        if (!$this->delivery->ownsClaim($claim)) {
            return null;
        }
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT i.event_type, convert_from(i.raw_body, 'UTF8') AS body
            FROM public.payment_gateway_inbox i JOIN public.background_outbox o ON o.reference_id = i.event_id
            WHERE i.event_id = ? AND o.id = ? AND o.message_type = 'payment.gateway_event' AND o.schema_version = 1
            SQL, [$message->referenceId, $message->intentId]);
        if (false === $row || !\is_string($row['body'])) {
            return DeliveryError::Permanent;
        }
        try {
            $decoded = json_decode($row['body'], true, 24, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return DeliveryError::Permanent;
        }
        $payment = \is_array($decoded) ? ($decoded['object'] ?? null) : null;
        $providerId = \is_array($payment) ? ($payment['id'] ?? null) : null;
        if (!\is_array($payment) || !\is_string($providerId) || !GatewayNotification::validId($providerId)) {
            return DeliveryError::Permanent;
        }
        if ('refund.succeeded' === $row['event_type']) {
            return $this->refunds->reconcile($payment, $providerId, $claim);
        }
        $operation = $this->db->fetchAssociative('SELECT order_id, amount_minor FROM public.payment_creation WHERE provider_id = ?', [$providerId]);
        if (false === $operation) {
            // Until the creation POST/replay establishes ownership, metadata alone is not a binding.
            return DeliveryError::OutcomeUnknown;
        }
        if (!\is_string($operation['order_id']) || !\is_int($operation['amount_minor'])
            || $providerId !== GatewayPayments::matchingId($payment, $operation['order_id'], $operation['amount_minor'])) {
            return DeliveryError::Permanent;
        }
        $verified = $this->gateway->current($providerId, $operation['order_id'], $operation['amount_minor']);

        return null === $verified ? DeliveryError::OutcomeUnknown : $this->transitions->apply($operation['order_id'], $providerId, $claim, $verified);
    }
}
