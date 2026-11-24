<?php

declare(strict_types=1);

use App\Integration\Messaging\BackgroundAmqp;
use App\Kernel;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use App\Module\Background\Repository\Outbox;
use App\Module\Background\Service\Consumer;
use App\Module\Background\Service\Relay;
use App\Tests\Support\BackgroundProbe;

require dirname(__DIR__).'/bootstrap.php';

$mode = $argv[1] ?? '';
$runId = $argv[2] ?? '';
if ('1' !== getenv('API_TEST_INFRASTRUCTURE') || !in_array($mode, ['seed', 'verify'], true) || !preg_match('/^[a-z0-9-]{1,32}$/D', $runId)) {
    throw new InvalidArgumentException('Usage on an isolated test runtime: background-broker-restart.php seed|verify RUN_ID');
}

$kernel = new Kernel('test', true);
$kernel->boot();
$db = $kernel->getContainer()->get('doctrine.dbal.default_connection');
$outbox = new Outbox($db);
$types = ['payment' => 'payment.restart_probe', 'notification' => 'notification.restart_probe', 'jobs' => 'jobs.restart_probe'];
$failureKey = 'broker-restart:'.$runId.':failure';

if ('seed' === $mode) {
    $transport = new BackgroundAmqp(BackgroundProbe::dsn());
    $transport->setup();
    $relay = new Relay($outbox, $transport);
    $failureId = $db->transactional(static fn (): string => $outbox->append($failureKey, 'jobs.restart_failure', 1, BackgroundProbe::REFERENCE));
    $failureClaim = $outbox->claim('restart-probe-'.$runId, 1, 30)[0] ?? null;
    if ($failureClaim?->id !== $failureId || !$relay->publish($failureClaim)
        || !(new Consumer($db, new Delivery($db), $outbox, $transport))->tick('jobs', 'restart-probe-'.$runId, [
            'jobs.restart_failure:1' => static fn () => DeliveryError::Permanent,
        ])) {
        throw new RuntimeException('A permanent background failure was not reported.');
    }
    foreach ($types as $route => $type) {
        $key = 'broker-restart:'.$runId.':'.$route;
        $id = $db->transactional(static fn (): string => $outbox->append($key, $type, 1, BackgroundProbe::REFERENCE));
        $claim = $outbox->claim('restart-probe-'.$runId, 1, 30)[0] ?? null;
        if ($claim?->id !== $id || !$relay->publish($claim)) {
            throw new RuntimeException('The isolated broker probe was not confirmed.');
        }
    }
    fwrite(STDOUT, "Confirmed persistent work and failure envelopes.\n");
} else {
    foreach ($types as $route => $type) {
        $key = 'broker-restart:'.$runId.':'.$route;
        $id = $db->fetchOne('SELECT id FROM public.background_outbox WHERE intent_key = ? AND published_at IS NOT NULL', [$key]);
        $queue = BackgroundProbe::queue('eventhub.background.'.$route);
        $envelope = $queue->get();
        if (!is_string($id) || $envelope?->getMessageId() !== $id || 2 !== $envelope->getDeliveryMode()
            || ['intentId' => $id, 'type' => $type, 'schemaVersion' => 1, 'referenceId' => BackgroundProbe::REFERENCE] !== json_decode($envelope->getBody(), true, flags: JSON_THROW_ON_ERROR)) {
            throw new RuntimeException('An expected persistent envelope was not recovered after broker restart.');
        }
        $queue->ack($envelope->getDeliveryTag());
        $db->executeStatement('DELETE FROM public.background_outbox WHERE intent_key = ?', [$key]);
    }
    $failureId = $db->fetchOne('SELECT id FROM public.background_outbox WHERE intent_key = ? AND published_at IS NOT NULL', [$failureKey]);
    $queue = BackgroundProbe::queue('eventhub.background.failure');
    $envelope = $queue->get();
    if (!is_string($failureId) || $envelope?->getMessageId() !== $failureId || 2 !== $envelope->getDeliveryMode()
        || ['schemaVersion' => 1, 'consumer' => 'jobs', 'intentId' => $failureId, 'errorCode' => 'permanent_handler_failure'] !== json_decode($envelope->getBody(), true, flags: JSON_THROW_ON_ERROR)) {
        throw new RuntimeException('The permanent failure was not recovered after broker restart.');
    }
    $queue->ack($envelope->getDeliveryTag());
    $db->executeStatement("DELETE FROM public.background_delivery WHERE consumer = 'jobs' AND intent_id = ?", [$failureId]);
    $db->executeStatement('DELETE FROM public.background_outbox WHERE intent_key = ?', [$failureKey]);
    fwrite(STDOUT, "Verified the three work envelopes and the permanent failure after broker restart.\n");
}
