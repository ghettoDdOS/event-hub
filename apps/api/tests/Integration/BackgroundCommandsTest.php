<?php

declare(strict_types=1);

use App\Module\Background\Repository\Outbox;
use App\Module\Notification\DTO\Notification;
use App\Module\Notification\DTO\ProofLink;
use App\Module\Notification\Service\NotificationQueue;
use App\Module\Notification\Service\ProofKeys;
use App\Tests\Support\BackgroundProbe;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;

it('keeps polling new outbox work until SIGTERM and exits without abandoning committed publication', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $outbox = new Outbox($db);
    $queue = BackgroundProbe::queue('eventhub.background.jobs');
    $console = static fn (string ...$arguments): Process => new Process(
        [PHP_BINARY, 'bin/console', ...$arguments, '--no-interaction'],
        dirname(__DIR__, 2),
        ['APP_ENV' => 'test'],
        timeout: 10,
    );
    $relay = $console('app:background:relay-once', '--loop');
    $keys = [];
    try {
        $console('app:background:setup')->mustRun();
        $relay->start();
        foreach (range(1, 2) as $batch) {
            $key = 'relay-loop-'.$batch.'-'.bin2hex(random_bytes(12));
            $keys[] = $key;
            $db->transactional(static fn () => $outbox->append($key, 'jobs.probe', 1, BackgroundProbe::REFERENCE));
            $deadline = microtime(true) + 3.0;
            do {
                $published = $db->fetchOne('SELECT published_at FROM public.background_outbox WHERE intent_key = ?', [$key]);
                if (null !== $published || !$relay->isRunning()) {
                    break;
                }
                usleep(20_000);
            } while (microtime(true) < $deadline);
            expect($published)->toBeString();
            expect($queue->get(AMQP_AUTOACK)?->getBody())->toContain(BackgroundProbe::REFERENCE);
        }
        $relay->signal(SIGTERM);
        expect($relay->wait())->toBe(0);
    } finally {
        $relay->stop(0);
        foreach ($keys as $key) {
            $db->executeStatement('DELETE FROM public.background_outbox WHERE intent_key = ?', [$key]);
        }
        $queue->purge();
    }
});

it('runs the operator relay and notification worker through the real console without printing the email', function (): void {
    expect(getenv('API_TEST_INFRASTRUCTURE'))->toBe('1');
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $broker = BackgroundProbe::queue('eventhub.background.notification');
    $keys = ['current' => base64_encode(random_bytes(32))];
    $queue = new NotificationQueue($db, new Outbox($db), new ProofKeys('current', $keys));
    $marker = 'notification-cli-'.bin2hex(random_bytes(12));
    $body = 'private-message-'.bin2hex(random_bytes(12));
    $link = 'https://web.example.test/verify#'.bin2hex(random_bytes(32));
    $notice = new Notification($marker, 'cli-proof@example.test', 'verify', 'en', 1, $marker, $body, new ProofLink($link, new DateTimeImmutable('+1 hour')));
    $id = $db->transactional(static fn (): string => $queue->enqueue($notice));
    $console = static fn (string ...$arguments): Process => new Process(
        [PHP_BINARY, 'bin/console', ...$arguments, '--no-interaction'],
        dirname(__DIR__, 2),
        [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '1',
            'NOTIFICATION_PROOF_ACTIVE_KEY' => 'current',
            'NOTIFICATION_PROOF_KEYS' => json_encode($keys, JSON_THROW_ON_ERROR),
        ],
        timeout: 10,
    );

    try {
        $setup = $console('app:background:setup');
        expect($setup->run())->toBe(0);
        expect(trim($setup->getOutput()))->toBe('Background topology ready.');

        $relay = $console('app:background:relay-once');
        expect($relay->run())->toBe(0);
        expect(trim($relay->getOutput()))->toBe('Claimed 1; published 1.');
        expect($db->fetchOne('SELECT published_at FROM public.background_outbox WHERE reference_id = ?', [$id]))->toBeString();
        $diagnosticOutput = '';
        foreach ([
            'SELECT COUNT(*) AS backlog FROM public.background_outbox WHERE published_at IS NULL',
            'SELECT consumer, stage, error_code, COUNT(*) FROM public.background_delivery GROUP BY consumer, stage, error_code',
            'SELECT proof_key_id, COUNT(*) FROM public.notification_delivery WHERE proof_key_id IS NOT NULL GROUP BY proof_key_id',
        ] as $query) {
            $diagnostics = $console('dbal:run-sql', $query);
            expect($diagnostics->run())->toBe(0);
            $diagnosticOutput .= $diagnostics->getOutput().$diagnostics->getErrorOutput();
        }

        $worker = $console('app:notifications:consume', '--once');
        expect($worker->run())->toBe(0);
        expect(trim($worker->getOutput()))->toBe('Notification delivery settled.');
        expect($relay->getErrorOutput().$worker->getErrorOutput().$diagnosticOutput)
            ->not->toContain($marker, $body, $notice->recipient, $link, $keys['current']);
        expect($db->fetchOne('SELECT stage FROM public.notification_delivery WHERE id = ?', [$id]))->toBe('sent');
        expect($db->fetchOne('SELECT proof_key_id FROM public.notification_delivery WHERE id = ?', [$id]))->toBeNull();
        expect($broker->get(AMQP_AUTOACK))->toBeNull();
        $http = HttpClient::create(['timeout' => 3, 'max_duration' => 5]);
        $messages = $http->request('GET', 'http://mailpit:8025/api/v1/messages')->toArray();
        expect(array_column($messages['messages'], 'Subject'))->toContain($marker);
    } finally {
        $broker->purge();
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id IN (SELECT id FROM public.background_outbox WHERE reference_id = ?)', [$id]);
        $db->executeStatement('DELETE FROM public.background_outbox WHERE reference_id = ?', [$id]);
        $db->executeStatement('DELETE FROM public.notification_delivery WHERE id = ?', [$id]);
    }
});

it('drains the active notification CLI delivery on SIGTERM without taking the next message', function (): void {
    expect(getenv('API_TEST_INFRASTRUCTURE'))->toBe('1');
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $outbox = new Outbox($db);
    $queue = new NotificationQueue($db, $outbox, new ProofKeys('', []));
    $marker = 'notification-drain-'.bin2hex(random_bytes(12));
    $first = new Notification($marker, 'drain@example.test', 'confirmed', 'en', 1, $marker, 'First message');
    $next = new Notification($marker, 'drain@example.test', 'cancelled', 'en', 1, $marker.'-next', 'Second message');
    [$firstId, $nextId] = $db->transactional(static fn (): array => [$queue->enqueue($first), $queue->enqueue($next)]);
    $db->executeStatement("UPDATE public.background_outbox SET available_at = clock_timestamp() - INTERVAL '2 seconds' WHERE reference_id = ?", [$firstId]);
    $db->executeStatement("UPDATE public.background_outbox SET available_at = clock_timestamp() + INTERVAL '1 hour' WHERE reference_id = ?", [$nextId]);
    $broker = BackgroundProbe::queue('eventhub.background.notification');
    $http = HttpClient::create(['timeout' => 3, 'max_duration' => 5]);
    $toxics = 'http://toxiproxy:8474/proxies/smtp/toxics';
    $env = ['APP_ENV' => 'test', 'APP_DEBUG' => '1'];
    $workdir = dirname(__DIR__, 2);
    $worker = new Process([PHP_BINARY, 'bin/console', 'app:notifications:consume', '--no-interaction'], $workdir, $env, timeout: 15);

    try {
        expect((new Process([PHP_BINARY, 'bin/console', 'app:background:setup'], $workdir, $env))->run())->toBe(0);
        expect((new Process([PHP_BINARY, 'bin/console', 'app:background:relay-once'], $workdir, $env))->run())->toBe(0);
        // UPDATE ... RETURNING does not guarantee publication order within one claimed batch.
        $db->executeStatement('UPDATE public.background_outbox SET available_at = clock_timestamp() WHERE reference_id = ?', [$nextId]);
        expect((new Process([PHP_BINARY, 'bin/console', 'app:background:relay-once'], $workdir, $env))->run())->toBe(0);
        $http->request('POST', $toxics, ['json' => [
            'name' => 'notification-drain-delay',
            'type' => 'latency',
            'stream' => 'downstream',
            'attributes' => ['latency' => 800],
        ]])->getContent();

        $worker->start();
        $deadline = microtime(true) + 10;
        do {
            $messages = $http->request('GET', 'http://mailpit:8025/api/v1/messages')->toArray();
            $accepted = \in_array($marker, array_column($messages['messages'], 'Subject'), true);
            if ($accepted) {
                break;
            }
            usleep(25_000);
        } while (microtime(true) < $deadline && $worker->isRunning());
        expect($accepted)->toBeTrue();
        expect($db->fetchOne('SELECT stage FROM public.notification_delivery WHERE id = ?', [$firstId]))->toBe('pending');
        $worker->signal(SIGTERM);
        expect($worker->wait())->toBe(0);
        expect($db->fetchOne('SELECT stage FROM public.notification_delivery WHERE id = ?', [$firstId]))->toBe('sent');
        expect($db->fetchOne('SELECT stage FROM public.notification_delivery WHERE id = ?', [$nextId]))->toBe('pending');
        $remaining = $broker->get(AMQP_AUTOACK);
        expect($remaining?->getBody())->toContain($nextId);
        expect($broker->get(AMQP_AUTOACK))->toBeNull();
    } finally {
        $worker->stop(0);
        $http->request('DELETE', $toxics.'/notification-drain-delay')->getStatusCode();
        $broker->purge();
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id IN (SELECT id FROM public.background_outbox WHERE reference_id IN (?, ?))', [$firstId, $nextId]);
        $db->executeStatement('DELETE FROM public.background_outbox WHERE reference_id IN (?, ?)', [$firstId, $nextId]);
        $db->executeStatement('DELETE FROM public.notification_delivery WHERE id IN (?, ?)', [$firstId, $nextId]);
    }
});
