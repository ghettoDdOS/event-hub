<?php

declare(strict_types=1);

use App\Integration\Messaging\BackgroundAmqp;
use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use App\Module\Background\Repository\Outbox;
use App\Module\Background\Service\Consumer;
use App\Module\Background\Service\Relay;
use App\Tests\Support\BackgroundProbe;
use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    expect(getenv('API_TEST_INFRASTRUCTURE'))->toBe('1');
});

it('schedules bounded delayed retries with the original identity and reports an unknown outcome durably', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $transport = new BackgroundAmqp(BackgroundProbe::dsn());
    $transport->setup();
    $outbox = new Outbox($db);
    $delivery = new Delivery($db);
    $relay = new Relay($outbox, $transport);
    expect(class_exists(Consumer::class))->toBeTrue();
    $claim = BackgroundProbe::claim($db, 'payment.retry_probe', 'retry-relay');
    $consumer = new Consumer($db, $delivery, $outbox, $transport);
    $payments = BackgroundProbe::queue('eventhub.background.payment');
    $failure = BackgroundProbe::queue('eventhub.background.failure');
    $handled = [];
    $handlers = [
        'payment.retry_probe:1' => static function (BackgroundMessage $message, DeliveryClaim $receipt) use (&$handled): DeliveryError {
            $handled[] = [$message->intentId, $message->referenceId, $receipt->attempt];

            return DeliveryError::OutcomeUnknown;
        },
    ];

    try {
        expect($relay->publish($claim))->toBeTrue();
        foreach ([1, 5, 15, 60, 300] as $index => $seconds) {
            expect($consumer->tick('payment', 'worker-a', $handlers))->toBeTrue();
            $row = $db->fetchAssociative(<<<'SQL'
                SELECT stage, attempts, error_code,
                    EXTRACT(EPOCH FROM (next_attempt_at - updated_at))::float AS delay
                FROM public.background_delivery WHERE consumer = 'payment' AND intent_id = ?
                SQL, [$claim->id]);
            expect($row)->toMatchArray(['stage' => 'retry_wait', 'attempts' => $index + 1, 'error_code' => 'external_outcome_unknown']);
            expect($row['delay'])->toBeGreaterThanOrEqual($seconds)->toBeLessThanOrEqual($seconds * 1.2);
            expect($outbox->claim('retry-relay', 1, 30))->toBe([]);
            expect($payments->get(AMQP_AUTOACK))->toBeNull();
            expect($failure->get(AMQP_AUTOACK))->toBeNull();

            $db->transactional(static function (Connection $db) use ($claim): void {
                $db->executeStatement("UPDATE public.background_delivery SET next_attempt_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE intent_id = ?", [$claim->id]);
                $db->executeStatement("UPDATE public.background_outbox SET available_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE delivery_intent_id = ? AND published_at IS NULL", [$claim->id]);
            });
            $retry = $outbox->claim('retry-relay', 1, 30)[0];
            expect($relay->publish($retry))->toBeTrue();
            $consumer = new Consumer($db, $delivery, $outbox, $transport);
        }

        expect($consumer->tick('payment', 'worker-b', $handlers))->toBeTrue();
        expect($handled)->toBe(array_map(static fn (int $attempt): array => [$claim->id, BackgroundProbe::REFERENCE, $attempt], range(1, 6)));
        expect($db->fetchAssociative('SELECT stage, attempts, error_code, next_attempt_at FROM public.background_delivery WHERE intent_id = ?', [$claim->id]))
            ->toBe(['stage' => 'failure_reported', 'attempts' => 6, 'error_code' => 'external_outcome_unknown', 'next_attempt_at' => null]);
        $reported = $failure->get(AMQP_AUTOACK);
        expect($reported?->getDeliveryMode())->toBe(2);
        expect(json_decode($reported->getBody(), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'schemaVersion' => 1,
            'consumer' => 'payment',
            'intentId' => $claim->id,
            'errorCode' => 'external_outcome_unknown',
        ]);
        expect($outbox->claim('retry-relay', 1, 30))->toBe([]);
        expect($payments->get(AMQP_AUTOACK))->toBeNull();
    } finally {
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id = ?', [$claim->id]);
        $db->executeStatement('DELETE FROM public.background_outbox WHERE delivery_intent_id = ?', [$claim->id]);
        BackgroundProbe::forget($db, $claim);
        $payments->purge();
        $failure->purge();
    }
});

it('quarantines poison and unknown versions without exposing their payloads or acknowledging an unroutable failure', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $transport = new BackgroundAmqp(BackgroundProbe::dsn());
    $transport->setup();
    $outbox = new Outbox($db);
    $consumer = new Consumer($db, new Delivery($db), $outbox, $transport);
    $failure = BackgroundProbe::queue('eventhub.background.failure');
    $jobs = BackgroundProbe::queue('eventhub.background.jobs');
    $id = $db->fetchOne('SELECT gen_random_uuid()');
    $unsupported = BackgroundProbe::claim($db, 'jobs.unknown_version', 'poison-relay', 42);
    $exchange = new AMQPExchange($jobs->getChannel());
    $exchange->setName('eventhub.background');
    $handled = static fn () => throw new RuntimeException('The version-one handler must not run.');
    $failure->unbind('eventhub.background', 'failure');

    try {
        $exchange->publish('not-json-with-private-fixture-data', 'jobs', AMQP_NOPARAM, ['message_id' => $id]);
        expect($consumer->tick('jobs', 'worker-a', []))->toBeFalse();
        expect($db->fetchOne('SELECT stage FROM public.background_delivery WHERE intent_id = ?', [$id]))->toBe('failed');
        expect($failure->get(AMQP_AUTOACK))->toBeNull();
        $failure->bind('eventhub.background', 'failure');
        expect($consumer->tick('jobs', 'worker-b', []))->toBeTrue();
        expect(json_decode($failure->get(AMQP_AUTOACK)->getBody(), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'schemaVersion' => 1,
            'consumer' => 'jobs:rejected',
            'intentId' => $id,
            'errorCode' => 'invalid_envelope',
        ]);

        expect((new Relay($outbox, $transport))->publish($unsupported))->toBeTrue();
        expect($consumer->tick('jobs', 'worker-a', ['jobs.unknown_version:1' => $handled]))->toBeTrue();
        expect(json_decode($failure->get(AMQP_AUTOACK)->getBody(), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'schemaVersion' => 1,
            'consumer' => 'jobs:rejected',
            'intentId' => $unsupported->id,
            'errorCode' => 'unsupported_envelope',
        ]);
        expect($db->fetchOne('SELECT attempts FROM public.background_delivery WHERE intent_id = ?', [$unsupported->id]))->toBe(1);
        expect($jobs->get(AMQP_AUTOACK))->toBeNull();
    } finally {
        $failure->bind('eventhub.background', 'failure');
        $jobs->purge();
        $failure->purge();
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id IN (?, ?)', [$id, $unsupported->id]);
        BackgroundProbe::forget($db, $unsupported);
    }
});

it('leaves a delivery unacked after a real crash and deduplicates its already committed effect', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $transport = new BackgroundAmqp(BackgroundProbe::dsn());
    $transport->setup();
    $outbox = new Outbox($db);
    $claim = BackgroundProbe::claim($db, 'jobs.effect_probe', 'consumer-relay');
    $relay = new Relay($outbox, $transport);
    $jobs = BackgroundProbe::queue('eventhub.background.jobs');
    $child = new Process([PHP_BINARY, 'tests/Support/consume-probe.php', 'crash'], dirname(__DIR__, 2), timeout: 10);

    try {
        expect($relay->publish($claim))->toBeTrue();
        $child->start();
        expect($child->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, "effect committed\n")))->toBeTrue();
        $child->signal(SIGKILL);
        $child->wait();
        expect($child->getTermSignal())->toBe(SIGKILL);
        expect($db->fetchOne('SELECT sess_id FROM public.sessions WHERE sess_id = ?', [$claim->id]))->toBe($claim->id);

        $message = $jobs->get();
        expect($message?->getMessageId())->toBe($claim->id);
        expect($message->isRedelivery())->toBeTrue();
        $jobs->nack($message->getDeliveryTag(), AMQP_REQUEUE);
        $consumer = new Consumer($db, new Delivery($db), $outbox, $transport);
        expect($consumer->tick('jobs', 'worker-restarted', [
            'jobs.effect_probe:1' => static fn () => throw new RuntimeException('A completed effect must not run again.'),
        ]))->toBeTrue();
        expect($jobs->get(AMQP_AUTOACK))->toBeNull();
    } finally {
        $child->stop(0);
        $jobs->purge();
        $db->executeStatement('DELETE FROM public.sessions WHERE sess_id = ?', [$claim->id]);
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id = ?', [$claim->id]);
        BackgroundProbe::forget($db, $claim);
    }
});

it('finishes and acknowledges the current delivery on SIGTERM without picking up the next one', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $transport = new BackgroundAmqp(BackgroundProbe::dsn());
    $transport->setup();
    $relay = new Relay(new Outbox($db), $transport);
    $first = BackgroundProbe::claim($db, 'jobs.effect_probe', 'signal-relay');
    $second = BackgroundProbe::claim($db, 'jobs.effect_probe', 'signal-relay');
    $jobs = BackgroundProbe::queue('eventhub.background.jobs');
    $child = new Process([PHP_BINARY, 'tests/Support/consume-probe.php', 'drain'], dirname(__DIR__, 2), timeout: 10);

    try {
        expect($relay->publish($first))->toBeTrue();
        expect($relay->publish($second))->toBeTrue();
        $child->start();
        expect($child->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, "handling\n")))->toBeTrue();
        $child->signal(SIGTERM);
        expect($child->wait())->toBe(0);
        expect($db->fetchOne('SELECT sess_id FROM public.sessions WHERE sess_id = ?', [$first->id]))->toBe($first->id);
        expect($db->fetchOne('SELECT stage FROM public.background_delivery WHERE intent_id = ?', [$first->id]))->toBe('completed');
        expect($db->fetchOne('SELECT stage FROM public.background_delivery WHERE intent_id = ?', [$second->id]))->toBeFalse();
        expect($jobs->get(AMQP_AUTOACK)?->getMessageId())->toBe($second->id);
        expect($jobs->get(AMQP_AUTOACK))->toBeNull();
    } finally {
        $child->stop(0);
        $jobs->purge();
        $db->executeStatement('DELETE FROM public.sessions WHERE sess_id IN (?, ?)', [$first->id, $second->id]);
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id IN (?, ?)', [$first->id, $second->id]);
        BackgroundProbe::forget($db, $first, $second);
    }
});
