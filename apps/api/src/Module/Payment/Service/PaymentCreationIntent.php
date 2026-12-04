<?php

declare(strict_types=1);

namespace App\Module\Payment\Service;

use App\Module\Background\Repository\Outbox;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class PaymentCreationIntent
{
    public function __construct(
        private Connection $connection,
        private Outbox $outbox,
        #[Autowire('%env(WEB_ORIGIN)%')] private string $webOrigin,
        private string $notificationUrl,
    ) {
    }

    public function append(string $orderId, int $totalMinor, string $locale): bool
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Payment creation requires the order transaction.');
        }
        if (!self::isHttpUrl($this->webOrigin) || !\in_array(parse_url($this->webOrigin, \PHP_URL_PATH), [null, '/'], true)
            || !\in_array($locale, ['ru', 'en'], true)
            || 1 !== preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $orderId)) {
            return false;
        }
        $returnUrl = rtrim($this->webOrigin, '/').'/'.$locale.'/orders/'.$orderId;
        if (!self::isHttpUrl($returnUrl) || !self::isHttpUrl($this->notificationUrl)
            || '/webhooks/gateway' !== parse_url($this->notificationUrl, \PHP_URL_PATH)) {
            return false;
        }
        $body = json_encode([
            'amount' => ['value' => sprintf('%d.%02d', intdiv($totalMinor, 100), $totalMinor % 100), 'currency' => 'RUB'],
            'metadata' => ['order_id' => $orderId],
            'return_url' => $returnUrl,
            'notification_url' => $this->notificationUrl,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        $id = $this->connection->fetchOne(<<<'SQL'
            INSERT INTO public.payment_creation (order_id, amount_minor, currency, request_bytes, request_hash, return_url, notification_url)
            VALUES (?, ?, 'RUB', convert_to(?, 'UTF8'), decode(?, 'hex'), ?, ?)
            RETURNING id
            SQL, [$orderId, $totalMinor, $body, hash('sha256', $body), $returnUrl, $this->notificationUrl]);
        if (!\is_string($id)) {
            throw new \UnexpectedValueException('Invalid payment operation ID.');
        }
        $this->outbox->append('payment-create:'.$id, 'payment.create', 1, $id);

        return true;
    }

    private static function isHttpUrl(string $url): bool
    {
        if (\strlen($url) > 2048 || false === filter_var($url, \FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);

        return \is_array($parts) && \in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            && isset($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment']);
    }
}
