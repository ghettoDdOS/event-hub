<?php

declare(strict_types=1);

namespace App\Integration\Payment;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class GatewayPayments
{
    private const string ID = '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/';
    private const int RESPONSE_LIMIT = 65536;

    public function __construct(
        #[Autowire(service: 'gateway.client')] private HttpClientInterface $client,
        private string $shopId,
        private string $secret,
        private string $publicOrigin,
    ) {
    }

    public function configured(): bool
    {
        return '' !== $this->shopId && '' !== $this->secret;
    }

    public function create(string $key, string $bytes, string $orderId, int $amountMinor): ?string
    {
        $payment = $this->read('POST', '/v1/payments', [
            'body' => $bytes,
            'headers' => ['Content-Type' => 'application/json', 'Idempotency-Key' => $key, 'Accept' => 'application/json'],
        ]);

        return self::matchingId($payment, $orderId, $amountMinor);
    }

    /** @return array{status: 'pending'|'succeeded'|'canceled', redirect: ?string}|null */
    public function current(string $providerId, string $orderId, int $amountMinor): ?array
    {
        if (!preg_match(self::ID, $providerId)) {
            return null;
        }
        $payment = $this->read('GET', '/v1/payments/'.$providerId);
        $status = $payment['status'] ?? null;
        if ($providerId !== self::matchingId($payment, $orderId, $amountMinor)
            || !\in_array($status, ['pending', 'succeeded', 'canceled'], true)
            || ('succeeded' === $status) !== ($payment['paid'] ?? null)) {
            return null;
        }
        $confirmation = $payment['confirmation'] ?? null;
        $origin = rtrim($this->publicOrigin, '/');
        $url = $origin.'/pay/'.$providerId;
        $expiresAt = $payment['expires_at'] ?? null;
        $redirect = 'pending' === $status && \is_string($expiresAt)
            && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?Z\z/', $expiresAt)
            && strtotime($expiresAt) > time()
            && false !== filter_var($origin, \FILTER_VALIDATE_URL)
            && preg_match('#\Ahttps?://[^/\s@?\#]+\z#', $origin)
            && \is_array($confirmation) && 'redirect' === ($confirmation['type'] ?? null)
            && $url === ($confirmation['confirmation_url'] ?? null) && \strlen($url) <= 2048
            ? $url : null;

        return ['status' => $status, 'redirect' => $redirect];
    }

    public function createRefund(string $key, string $bytes, string $paymentId, int $amountMinor): ?string
    {
        return self::matchingRefundId($this->read('POST', '/v1/refunds', [
            'body' => $bytes,
            'headers' => ['Content-Type' => 'application/json', 'Idempotency-Key' => $key, 'Accept' => 'application/json'],
        ]), $paymentId, $amountMinor);
    }

    public function verifiedRefund(string $refundId, string $paymentId, int $amountMinor): bool
    {
        return 1 === preg_match(self::ID, $refundId) && $refundId === self::matchingRefundId(
            $this->read('GET', '/v1/refunds/'.$refundId),
            $paymentId,
            $amountMinor,
        );
    }

    /** @param array<mixed>|null $refund */
    public static function matchingRefundId(?array $refund, string $paymentId, int $amountMinor): ?string
    {
        $id = $refund['id'] ?? null;
        $amount = $refund['amount'] ?? null;

        return \is_string($id) && 1 === preg_match(self::ID, $id)
            && $paymentId === ($refund['payment_id'] ?? null) && 'succeeded' === ($refund['status'] ?? null)
            && \is_array($amount) && 'RUB' === ($amount['currency'] ?? null)
            && sprintf('%d.%02d', intdiv($amountMinor, 100), $amountMinor % 100) === ($amount['value'] ?? null) ? $id : null;
    }

    /** @param array<mixed>|null $payment */
    public static function matchingId(?array $payment, string $orderId, int $amountMinor): ?string
    {
        $id = $payment['id'] ?? null;
        $amount = $payment['amount'] ?? null;
        $metadata = $payment['metadata'] ?? null;
        if (!\is_string($id) || !preg_match(self::ID, $id) || !\is_array($amount)
            || 'RUB' !== ($amount['currency'] ?? null)
            || sprintf('%d.%02d', intdiv($amountMinor, 100), $amountMinor % 100) !== ($amount['value'] ?? null)
            || !\is_array($metadata) || $orderId !== ($metadata['order_id'] ?? null)) {
            return null;
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<mixed>|null
     */
    private function read(string $method, string $path, array $options = []): ?array
    {
        if (!$this->configured()) {
            return null;
        }
        try {
            $response = $this->client->request($method, $path, $options + [
                'headers' => ['Accept' => 'application/json'],
                'auth_basic' => [$this->shopId, $this->secret],
                'buffer' => false, 'max_redirects' => 0, 'timeout' => 3, 'max_duration' => 3,
            ]);
            try {
                if (200 !== $response->getStatusCode()
                    || !preg_match('/\Aapplication\/json(?:;|\z)/i', $response->getHeaders(false)['content-type'][0] ?? '')) {
                    return null;
                }
                $body = '';
                foreach ($this->client->stream($response, 3.0) as $chunk) {
                    if ($chunk->isTimeout()) {
                        return null;
                    }
                    $body .= $chunk->getContent();
                    if (\strlen($body) > self::RESPONSE_LIMIT) {
                        return null;
                    }
                }
                $value = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);

                return \is_array($value) ? $value : null;
            } finally {
                $response->cancel();
            }
        } catch (TransportExceptionInterface|\JsonException) {
            return null;
        }
    }
}
