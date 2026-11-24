<?php

declare(strict_types=1);

namespace App\Integration\Messaging;

use App\Module\Background\DTO\OutboxClaim;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;

final readonly class BackgroundAmqp
{
    public const string EXCHANGE = 'eventhub.background';
    private const array QUEUES = [
        'payment' => self::EXCHANGE.'.payment',
        'expiry' => self::EXCHANGE.'.expiry',
        'notification' => self::EXCHANGE.'.notification',
        'jobs' => self::EXCHANGE.'.jobs',
    ];
    private const string FAILURE_QUEUE = self::EXCHANGE.'.failure';

    private Connection $connection;
    private Connection $receiver;

    public function __construct(#[\SensitiveParameter] string $dsn, private float $confirmTimeout = 3.0)
    {
        if (!is_finite($confirmTimeout) || $confirmTimeout <= 0) {
            throw new \InvalidArgumentException('The AMQP confirm timeout must be positive and finite.');
        }

        $options = [
            'connect_timeout' => 3.0,
            'read_timeout' => 3.0,
            'write_timeout' => 3.0,
            'rpc_timeout' => 3.0,
            'confirm_timeout' => $confirmTimeout,
            'auto_setup' => false,
            'persistent' => 'false',
            'exchange' => ['name' => self::EXCHANGE, 'type' => \AMQP_EX_TYPE_DIRECT, 'flags' => \AMQP_DURABLE],
            'queues' => [],
        ];
        foreach (self::QUEUES as $route => $queue) {
            $options['queues'][$queue] = ['flags' => \AMQP_DURABLE, 'binding_keys' => [$route]];
        }
        $options['queues'][self::FAILURE_QUEUE] = ['flags' => \AMQP_DURABLE, 'binding_keys' => ['failure']];

        $query = parse_url($dsn, \PHP_URL_QUERY);
        if (\is_string($query)) {
            parse_str($query, $overrides);
            if (array_intersect_key($overrides, $options)) {
                throw new \InvalidArgumentException('The AMQP DSN cannot override background topology or publish timeouts.');
            }
        }
        $this->connection = Connection::fromDsn($dsn, $options);
        $this->receiver = Connection::fromDsn($dsn, $options);
    }

    public function setup(): void
    {
        $this->channel($this->connection);
        $this->connection->exchange()->declareExchange();
        foreach (self::QUEUES + ['failure' => self::FAILURE_QUEUE] as $route => $queueName) {
            $queue = $this->connection->queue($queueName);
            $queue->declareQueue();
            $queue->bind(self::EXCHANGE, $route);
        }
    }

    public function publish(OutboxClaim $claim): PublishOutcome
    {
        $route = 'booking.expire' === $claim->messageType ? 'expiry' : match (explode('.', $claim->messageType, 2)[0]) {
            'payment', 'refund' => 'payment',
            'notification' => 'notification',
            default => 'jobs',
        };
        $intentId = $claim->deliveryIntentId ?? $claim->id;

        return $this->publishConfirmed($route, $intentId, [
            'intentId' => $intentId,
            'type' => $claim->messageType,
            'schemaVersion' => $claim->schemaVersion,
            'referenceId' => $claim->referenceId,
        ]);
    }

    public function publishFailure(string $consumer, string $intentId, string $errorCode): PublishOutcome
    {
        return $this->publishConfirmed('failure', $intentId, [
            'schemaVersion' => 1,
            'consumer' => $consumer,
            'intentId' => $intentId,
            'errorCode' => $errorCode,
        ]);
    }

    /** @param \Closure(\AMQPEnvelope): bool $handle */
    public function receive(string $route, \Closure $handle): bool
    {
        $name = self::QUEUES[$route] ?? throw new \InvalidArgumentException('Unknown background queue.');
        try {
            $this->channel($this->receiver);
            $message = $this->receiver->get($name);
            if (null === $message) {
                return false;
            }

            $settled = $handle($message);
            $sent = $settled
                ? $this->receiver->ack($message, $name)
                : $this->receiver->nack($message, $name, \AMQP_REQUEUE);
            if (!$sent) {
                throw new \RuntimeException('Could not settle the AMQP delivery.');
            }

            return $settled;
        } catch (\Throwable $failure) {
            // Closing the manual-ack channel requeues the outstanding delivery.
            $this->receiver->clear();
            throw $failure;
        }
    }

    /** @param array<string, string|int> $payload */
    private function publishConfirmed(string $route, string $id, array $payload): PublishOutcome
    {
        $body = json_encode($payload, \JSON_THROW_ON_ERROR);
        $returned = false;
        $confirm = null;
        $awaitingConfirm = false;
        try {
            $channel = $this->channel($this->connection);
            // One in-flight publish per channel. A return precedes the corresponding confirm.
            $channel->setReturnCallback(static function () use (&$returned): bool {
                $returned = true;

                return true;
            });
            $channel->setConfirmCallback(
                static function () use (&$confirm): bool {
                    $confirm = PublishOutcome::Confirmed;

                    return false;
                },
                static function () use (&$confirm): bool {
                    $confirm = PublishOutcome::Nacked;

                    return false;
                },
            );
            $this->connection->exchange()->publish($body, $route, \AMQP_MANDATORY, [
                'content_type' => 'application/json',
                'delivery_mode' => 2,
                'message_id' => $id,
            ]);
            $awaitingConfirm = true;
            $channel->waitForConfirm($this->confirmTimeout);
        } catch (\AMQPException $failure) {
            // A late confirm on this channel must not be read as the next message's confirm.
            $this->connection->clear();
            if ($returned) {
                return PublishOutcome::Unroutable;
            }

            return $awaitingConfirm && $failure instanceof \AMQPQueueException && 'Wait timeout exceed' === $failure->getMessage()
                ? PublishOutcome::ConfirmTimeout
                : PublishOutcome::TransportError;
        }

        return $returned ? PublishOutcome::Unroutable : ($confirm ?? PublishOutcome::TransportError);
    }

    private function channel(Connection $connection): \AMQPChannel
    {
        $channel = $connection->channel();
        if (!$channel->isConnected()) {
            $connection->clear();

            return $connection->channel();
        }

        return $channel;
    }
}
