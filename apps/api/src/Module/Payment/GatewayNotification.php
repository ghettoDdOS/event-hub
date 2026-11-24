<?php

declare(strict_types=1);

namespace App\Module\Payment;

final class GatewayNotification
{
    public static function validId(mixed $value): bool
    {
        return \is_string($value) && 1 === preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $value);
    }

    public static function eventType(#[\SensitiveParameter] \stdClass $notification): ?string
    {
        $event = $notification->event ?? null;
        $object = $notification->object ?? null;
        if (!self::validId($notification->id ?? null) || 'notification' !== ($notification->type ?? null)
            || !self::instant($notification->created_at ?? null) || !$object instanceof \stdClass
            || !self::validId($object->id ?? null) || !self::money($object->amount ?? null)
            || !self::instant($object->created_at ?? null) || !property_exists($object, 'description')
            || (null !== $object->description && !\is_string($object->description))) {
            return null;
        }

        return match ($event) {
            'payment.succeeded' => self::payment($object, 'succeeded') ? $event : null,
            'payment.canceled' => self::payment($object, 'canceled') ? $event : null,
            'refund.succeeded' => self::validId($object->payment_id ?? null) && 'succeeded' === ($object->status ?? null)
                && (null === $object->description || mb_strlen($object->description, 'UTF-8') <= 250) ? $event : null,
            default => null,
        };
    }

    private static function payment(#[\SensitiveParameter] \stdClass $payment, string $status): bool
    {
        $confirmation = $payment->confirmation ?? null;
        $metadata = $payment->metadata ?? null;
        if ($status !== ($payment->status ?? null) || ('succeeded' === $status) !== ($payment->paid ?? null)
            || !self::money($payment->refunded_amount ?? null) || !self::instant($payment->expires_at ?? null)
            || true !== ($payment->test ?? null) || !$metadata instanceof \stdClass || \count(get_object_vars($metadata)) > 16
            || !$confirmation instanceof \stdClass || 'redirect' !== ($confirmation->type ?? null)
            || !\is_string($confirmation->confirmation_url ?? null)) {
            return false;
        }
        if (property_exists($payment, 'captured_at') && !self::instant($payment->captured_at)) {
            return false;
        }
        if (property_exists($payment, 'cancellation_details')) {
            $details = $payment->cancellation_details;
            if (!$details instanceof \stdClass || !\in_array($details->party ?? null, ['gateway', 'payer'], true)
                || !\in_array($details->reason ?? null, ['expired_on_confirmation', 'canceled_by_payer'], true)) {
                return false;
            }
        }

        return true;
    }

    private static function money(mixed $value): bool
    {
        return $value instanceof \stdClass && 'RUB' === ($value->currency ?? null) && \is_string($value->value ?? null)
            && 1 === preg_match('/\A[0-9]+\.[0-9]{2}\z/', $value->value);
    }

    private static function instant(mixed $value): bool
    {
        if (!\is_string($value) || 1 !== preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]+)?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/i', $value)) {
            return false;
        }
        $parsed = date_parse($value);

        return 0 === $parsed['warning_count'] && 0 === $parsed['error_count'];
    }
}
