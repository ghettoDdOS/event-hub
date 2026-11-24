<?php

declare(strict_types=1);

namespace App\Module\Payment\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-type Payment array{status: string, redirectUrl?: string, refundProcessing: bool}
 */
final readonly class PaymentRead
{
    public function __construct(
        private Connection $db,
        #[Autowire('%env(default:payment.empty:GATEWAY_PUBLIC_URL)%')] private string $gatewayOrigin,
    ) {
    }

    /**
     * @param array<string, bool> $payable keyed by authorized paid order ID
     *
     * @return array<string, Payment>
     */
    public function orders(array $payable): array
    {
        if ([] === $payable) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative('SELECT p.order_id, p.stage, p.provider_status, p.redirect_url, p.provider_id,
            EXISTS (SELECT 1 FROM public.payment_refund f
                WHERE f.provider_payment_id=p.provider_id AND f.stage<> \'succeeded\') AS refund_processing
            FROM public.payment_creation p WHERE p.order_id IN ('.self::parameters($payable).')', array_keys($payable));
        $payments = [];
        foreach ($rows as $row) {
            if (!\is_string($row['order_id']) || !\is_bool($row['refund_processing'])) {
                throw new \UnexpectedValueException('Invalid payment projection.');
            }
            $id = $row['order_id'];
            $redirect = $row['redirect_url'];
            $origin = rtrim($this->gatewayOrigin, '/');
            $canRedirect = $payable[$id] && \is_string($redirect) && \is_string($row['provider_id'])
                && 1 === preg_match('#\Ahttps?://[^/\s@?\#]+\z#', $origin)
                && $redirect === $origin.'/pay/'.$row['provider_id'];
            $status = match (true) {
                'succeeded' === $row['provider_status'] => 'succeeded',
                'canceled' === $row['provider_status'] => 'canceled',
                'started' === $row['stage'] => 'reconciling',
                $payable[$id] && 'planned' === $row['stage'] => 'preparing',
                $canRedirect && 'pending' === $row['provider_status'] => 'awaitingPayment',
                default => 'unavailable',
            };
            $payments[$id] = ['status' => $status, 'refundProcessing' => $row['refund_processing']];
            if ('awaitingPayment' === $status) {
                $payments[$id]['redirectUrl'] = $redirect;
            }
        }

        return $payments;
    }

    /**
     * @param list<string> $registrations authorized registration IDs
     *
     * @return array<string, 'succeeded'|'processing'>
     */
    public function refunds(array $registrations): array
    {
        if ([] === $registrations) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative('SELECT a.registration_id, f.stage
            FROM public.payment_refund_allocation a JOIN public.payment_refund f ON f.id=a.refund_id
            WHERE a.registration_id IN ('.self::parameters($registrations).')', $registrations);
        $refunds = [];
        foreach ($rows as $row) {
            if (!\is_string($row['registration_id'])) {
                throw new \UnexpectedValueException('Invalid refund projection.');
            }
            $refunds[$row['registration_id']] = 'succeeded' === $row['stage'] ? 'succeeded' : 'processing';
        }

        return $refunds;
    }

    /** @param array<array-key, mixed> $batch */
    private static function parameters(array $batch): string
    {
        if (\count($batch) > 100) {
            throw new \InvalidArgumentException('Payment read batch exceeds the maximum.');
        }

        return implode(',', array_fill(0, \count($batch), '?'));
    }
}
