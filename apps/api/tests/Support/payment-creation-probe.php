<?php

declare(strict_types=1);

use App\Integration\Messaging\BackgroundAmqp;
use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\DTO\DeliveryState;
use App\Module\Background\Repository\Delivery;
use App\Module\Background\Repository\Outbox;
use App\Module\Background\Service\Consumer;
use App\Module\Payment\Service\ApplyPaymentState;
use App\Module\Payment\Service\CreatePayment;
use App\Module\Payment\Service\ReconcileGatewayEvent;
use App\Module\Payment\Service\RefundPayment;
use App\Tests\Support\BackgroundProbe;
use Doctrine\DBAL\Connection;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new App\Kernel('test', true);
$kernel->boot();
$services = $kernel->getContainer()->get('test.service_container');
$db = $services->get(Connection::class);
$delivery = new Delivery($db);
if ('late-success' === ($argv[4] ?? null)) {
    $claim = $delivery->claim('payment', $argv[1], 'late-payment-probe', 15);
    if (!$claim instanceof DeliveryClaim) {
        throw new RuntimeException('Expected a payment delivery claim.');
    }
    fwrite(STDOUT, $db->fetchOne('SELECT pg_backend_pid()')."\n");
    fflush(STDOUT);
    $error = $services->get(ApplyPaymentState::class)->apply($argv[2], $argv[3], $claim, ['status' => 'succeeded', 'redirect' => null]);
    fwrite(STDOUT, json_encode(['lateResult' => $error?->value], JSON_THROW_ON_ERROR)."\n");
    exit(0);
}
if ('payment.gateway_event' === ($argv[4] ?? null)) {
    $consumer = new Consumer($db, $delivery, new Outbox($db), new BackgroundAmqp(BackgroundProbe::dsn()));
    $settled = $consumer->tick('payment', $argv[3], [
        'payment.gateway_event:1' => static function (BackgroundMessage $message, DeliveryClaim $claim) use ($services, $argv, $delivery): ?DeliveryError {
            if ('lose-ack' !== $argv[5] || $message->intentId !== $argv[1] || $message->referenceId !== $argv[2]) {
                throw new RuntimeException('An already committed webhook must never execute on redelivery.');
            }
            $error = $services->get(ReconcileGatewayEvent::class)->handle($message, $claim);
            if (null === $error && DeliveryState::Completed === $delivery->state('payment', $message->intentId)) {
                // Exit while RabbitMQ still has an unacknowledged message.
                exit(17);
            }

            return $error;
        },
    ]);
    fwrite(STDOUT, $settled ? "already-completed\n" : "empty\n");
    exit(0);
}
$claim = $delivery->claim('payment', $argv[1], $argv[3], 15);
if (!$claim instanceof DeliveryClaim) {
    throw new RuntimeException('Expected a payment delivery claim.');
}
$error = 'refund' === ($argv[4] ?? null)
    ? $services->get(RefundPayment::class)->handle(new BackgroundMessage($argv[1], 'payment.refund', 1, $argv[2]), $claim)
    : $services->get(CreatePayment::class)->handle(new BackgroundMessage($argv[1], 'payment.create', 1, $argv[2]), $claim);
fwrite(STDOUT, ($error?->value ?? $delivery->state('payment', $argv[1])->value)."\n");
