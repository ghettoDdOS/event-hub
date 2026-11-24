<?php

declare(strict_types=1);

use App\Integration\Messaging\BackgroundAmqp;
use App\Module\Background\Repository\Outbox;
use App\Module\Background\Service\Relay;
use App\Tests\Support\BackgroundProbe;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    expect(getenv('API_TEST_INFRASTRUCTURE'))->toBe('1');
});

it('publishes a persistent versioned envelope to the intended queue before marking it published', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $transport = new BackgroundAmqp(BackgroundProbe::dsn());
    $transport->setup();
    $payments = BackgroundProbe::queue('eventhub.background.payment');
    $claim = BackgroundProbe::claim($db, 'payment.create', 'relay-test');

    try {
        expect((new Relay(new Outbox($db), $transport))->publish($claim))->toBeTrue();
        expect($db->fetchOne('SELECT published_at FROM public.background_outbox WHERE id = ?', [$claim->id]))->toBeString();
        $message = $payments->get(AMQP_AUTOACK);
        expect($message?->getDeliveryMode())->toBe(2);
        expect($message?->getMessageId())->toBe($claim->id);
        expect($message?->getContentType())->toBe('application/json');
        expect(json_decode($message->getBody(), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'intentId' => $claim->id,
            'type' => 'payment.create',
            'schemaVersion' => 1,
            'referenceId' => BackgroundProbe::REFERENCE,
        ]);
    } finally {
        BackgroundProbe::forget($db, $claim);
    }
});

it('does not mark an unroutable mandatory publication despite the broker confirm', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $transport = new BackgroundAmqp(BackgroundProbe::dsn());
    $transport->setup();
    $notifications = BackgroundProbe::queue('eventhub.background.notification');
    $claim = BackgroundProbe::claim($db, 'notification.send', 'relay-return');
    $notifications->unbind('eventhub.background', 'notification');

    try {
        expect((new Relay(new Outbox($db), $transport))->publish($claim))->toBeFalse();
        expect($db->fetchAssociative('SELECT published_at, error_code FROM public.background_outbox WHERE id = ?', [$claim->id]))
            ->toBe(['published_at' => null, 'error_code' => 'amqp_unroutable']);
        expect($notifications->get(AMQP_AUTOACK))->toBeNull();
    } finally {
        $notifications->bind('eventhub.background', 'notification');
        BackgroundProbe::forget($db, $claim);
    }
});

it('records an ambiguous confirm timeout, then recovers without reusing the missing confirm', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $http = HttpClient::create(['timeout' => 3, 'max_duration' => 5]);
    $proxy = 'http://toxiproxy:8474/proxies/background-amqp';
    $http->request('POST', 'http://toxiproxy:8474/proxies', ['json' => [
        'name' => 'background-amqp',
        'listen' => '0.0.0.0:15673',
        'upstream' => 'rabbitmq:5672',
    ]])->getContent();
    $jobs = $claim = null;
    try {
        $dsn = parse_url(BackgroundProbe::dsn());
        $transport = new BackgroundAmqp(sprintf('amqp://%s:%s@toxiproxy:15673%s', $dsn['user'], $dsn['pass'], $dsn['path']), 0.3);
        $outbox = new Outbox($db);
        $relay = new Relay($outbox, $transport);
        $transport->setup();
        $jobs = BackgroundProbe::queue('eventhub.background.jobs');
        $claim = BackgroundProbe::claim($db, 'jobs.timeout_probe', 'relay-timeout');
        $http->request('POST', $proxy.'/toxics', ['json' => [
            'name' => 'delay-confirms',
            'type' => 'latency',
            'stream' => 'downstream',
            'attributes' => ['latency' => 1500, 'jitter' => 0],
        ]])->getContent();
        expect($relay->publish($claim))->toBeFalse();
        expect($db->fetchAssociative('SELECT published_at, error_code FROM public.background_outbox WHERE id = ?', [$claim->id]))
            ->toBe(['published_at' => null, 'error_code' => 'amqp_confirm_timeout']);

        $http->request('DELETE', $proxy.'/toxics/delay-confirms')->getContent();
        $db->executeStatement("UPDATE public.background_outbox SET lease_expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE id = ?", [$claim->id]);
        $retry = $outbox->claim('relay-retry', 1, 30)[0];
        expect($retry->id)->toBe($claim->id);
        expect($retry->fencingToken)->toBe(2);
        expect($relay->publish($retry))->toBeTrue();
        expect($db->fetchOne('SELECT error_code FROM public.background_outbox WHERE id = ?', [$claim->id]))->toBeNull();
        expect($jobs->get(AMQP_AUTOACK)?->getMessageId())->toBe($claim->id);
    } finally {
        $http->request('DELETE', $proxy)->getContent();
        if (null !== $claim) {
            BackgroundProbe::forget($db, $claim);
            $jobs->get(AMQP_AUTOACK);
        }
    }
});

it('replays the same message identity after a crash following confirm but before the SQL mark', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $transport = new BackgroundAmqp(BackgroundProbe::dsn());
    $transport->setup();
    $payments = BackgroundProbe::queue('eventhub.background.payment');
    $claim = BackgroundProbe::claim($db, 'refund.create', 'relay-crash');
    $child = new Process([PHP_BINARY, 'tests/Support/outbox-probe.php', 'publish', $claim->id], dirname(__DIR__, 2), timeout: 10);

    try {
        $child->start();
        expect($child->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, "published\n")))->toBeTrue();
        $child->signal(SIGKILL);
        $child->wait();
        expect($child->getTermSignal())->toBe(SIGKILL);
        expect($db->fetchOne('SELECT published_at FROM public.background_outbox WHERE id = ?', [$claim->id]))->toBeNull();

        $db->executeStatement("UPDATE public.background_outbox SET lease_expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE id = ?", [$claim->id]);
        $outbox = new Outbox($db);
        $retry = $outbox->claim('relay-restart', 1, 30)[0];
        $relay = new Relay($outbox, $transport);
        expect($outbox->markPublished($claim))->toBeFalse();
        expect($relay->publish($claim))->toBeFalse();
        expect($relay->publish($retry))->toBeTrue();
        $first = $payments->get(AMQP_AUTOACK);
        $second = $payments->get(AMQP_AUTOACK);
        expect($first?->getMessageId())->toBe($claim->id);
        expect($second?->getMessageId())->toBe($claim->id);
        expect($first->getBody())->toBe($second->getBody());
        expect($payments->get(AMQP_AUTOACK))->toBeNull();
    } finally {
        $child->stop(0);
        BackgroundProbe::forget($db, $claim);
    }
});
