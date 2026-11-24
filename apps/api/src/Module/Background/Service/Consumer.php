<?php

declare(strict_types=1);

namespace App\Module\Background\Service;

use App\Integration\Messaging\BackgroundAmqp;
use App\Integration\Messaging\PublishOutcome;
use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\DTO\DeliveryState;
use App\Module\Background\Repository\Delivery;
use App\Module\Background\Repository\Outbox;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

final readonly class Consumer
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/';

    public function __construct(
        private Connection $connection,
        private Delivery $delivery,
        private Outbox $outbox,
        private BackgroundAmqp $amqp,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @param array<string, \Closure(BackgroundMessage, DeliveryClaim): ?DeliveryError> $handlers */
    public function run(string $queue, string $worker, array $handlers, int $leaseSeconds = 60): void
    {
        if ([] === $handlers) {
            throw new \InvalidArgumentException('A background worker requires registered handlers.');
        }
        $stopping = false;
        $previous = pcntl_signal_get_handler(\SIGTERM);
        $async = pcntl_async_signals(true);
        try {
            if (!pcntl_signal(\SIGTERM, static function () use (&$stopping): void {
                $stopping = true;
            })) {
                throw new \RuntimeException('Could not register the background shutdown handler.');
            }
            while (!$stopping) {
                if (!$this->tick($queue, $worker, $handlers, $leaseSeconds)) {
                    usleep(250_000);
                }
            }
        } finally {
            pcntl_signal(\SIGTERM, $previous);
            pcntl_async_signals($async);
        }
    }

    /** @param array<string, \Closure(BackgroundMessage, DeliveryClaim): ?DeliveryError> $handlers keyed by type:schemaVersion */
    public function tick(string $queue, string $worker, array $handlers, int $leaseSeconds = 60): bool
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('Consumer polling must be outside the caller transaction.');
        }

        return $this->amqp->receive($queue, function (\AMQPEnvelope $envelope) use ($queue, $worker, $handlers, $leaseSeconds): bool {
            $message = $this->decode($envelope);
            $handler = null === $message ? null : ($handlers[$message->type.':'.$message->schemaVersion] ?? null);
            if (null === $message || null === $handler) {
                $messageId = $envelope->getMessageId();
                $rejectedConsumer = $queue.':rejected';
                $id = $this->delivery->rejectEnvelope(
                    $rejectedConsumer,
                    \is_string($messageId) && preg_match(self::UUID_PATTERN, $messageId) ? $messageId : null,
                    null === $message ? DeliveryError::InvalidEnvelope : DeliveryError::UnsupportedEnvelope,
                );

                return $this->reportFailure($rejectedConsumer, $id);
            }
            $claim = $this->delivery->claim($queue, $message->intentId, $worker, $leaseSeconds);
            if ($claim instanceof DeliveryState) {
                return $this->settle($claim, $queue, $message->intentId);
            }

            $error = $handler($message, $claim);
            if ($this->connection->isTransactionActive()) {
                throw new \LogicException('The handler must close its transaction before the delivery can settle.');
            }
            if (null === $error) {
                return DeliveryState::Completed === $this->delivery->state($queue, $message->intentId);
            }

            $state = $this->connection->transactional(function () use ($claim, $message, $error): DeliveryState {
                $result = $this->delivery->recordError($claim, $error);
                if ($result instanceof \DateTimeImmutable) {
                    $this->outbox->appendRetry($claim, $message, $result);

                    return DeliveryState::RetryWait;
                }

                return $result;
            });
            $ids = match ($message->type) {
                'payment.create', 'payment.refund' => ['operationId' => $message->referenceId],
                'booking.expire' => ['orderId' => $message->referenceId],
                default => [],
            };
            $this->logger?->warning('background_delivery_error', $ids + ['intentId' => $message->intentId, 'code' => $error->value]);

            return $this->settle($state, $queue, $message->intentId);
        });
    }

    private function decode(\AMQPEnvelope $envelope): ?BackgroundMessage
    {
        $body = $envelope->getBody();
        if ('application/json' !== $envelope->getContentType() || \strlen($body) > 2048) {
            return null;
        }
        try {
            $payload = json_decode($body, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($payload) || 4 !== \count($payload)
            || !\is_string($payload['intentId'] ?? null) || !preg_match(self::UUID_PATTERN, $payload['intentId'])
            || $envelope->getMessageId() !== $payload['intentId']
            || !\is_string($payload['type'] ?? null) || !preg_match('/\A[a-z][a-z0-9_.-]{0,127}\z/', $payload['type'])
            || !\is_int($payload['schemaVersion'] ?? null) || $payload['schemaVersion'] < 1 || $payload['schemaVersion'] > 2_147_483_647
            || !\is_string($payload['referenceId'] ?? null) || !preg_match(self::UUID_PATTERN, $payload['referenceId'])) {
            return null;
        }

        return new BackgroundMessage($payload['intentId'], $payload['type'], $payload['schemaVersion'], $payload['referenceId']);
    }

    private function settle(DeliveryState $state, string $consumer, string $id): bool
    {
        return match ($state) {
            DeliveryState::Completed, DeliveryState::RetryWait, DeliveryState::FailureReported => true,
            DeliveryState::Processing => false,
            DeliveryState::Failed => $this->reportFailure($consumer, $id),
        };
    }

    private function reportFailure(string $consumer, string $id): bool
    {
        $code = $this->delivery->failure($consumer, $id);
        if (null === $code) {
            return DeliveryState::FailureReported === $this->delivery->state($consumer, $id);
        }
        if (PublishOutcome::Confirmed !== $this->amqp->publishFailure($consumer, $id, $code->value)) {
            return false;
        }
        $this->delivery->markFailureReported($consumer, $id);

        return true;
    }
}
