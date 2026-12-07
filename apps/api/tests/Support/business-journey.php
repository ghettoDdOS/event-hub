<?php

declare(strict_types=1);

use App\Kernel;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

require dirname(__DIR__).'/bootstrap.php';

final class BusinessJourney
{
    private const array LOCALES = ['ru', 'en'];
    private const string ORIGIN = 'https://eventhub.example.test';
    private const string API = 'https://api.eventhub.example.test';
    private const string TOXIC = 'http://toxiproxy:8474/proxies/smtp/toxics';
    private const array LATE_EVENTS = [
        'ru' => '00000000-0000-4000-8000-000000000004',
        'en' => '00000000-0000-4000-8000-000000000005',
    ];
    private Connection $db;
    private KernelBrowser $browser;
    private HttpClientInterface $http;
    private string $step = 'configuration';

    public function run(string $phase): void
    {
        try {
            self::check('test' === getenv('APP_ENV') && str_contains((string) getenv('TEST_DATABASE_URL'), '@api-db:5432/eventhub_journey?')
                && \strlen((string) getenv('JOURNEY_ACCOUNT_PASSWORD')) >= 32 && 'http://payment-gateway:8080' === getenv('GATEWAY_API_URL'));
            $kernel = new Kernel('test', false);
            $kernel->boot();
            $this->db = $kernel->getContainer()->get('test.service_container')->get(Connection::class);
            $this->browser = new KernelBrowser($kernel);
            $this->browser->disableReboot();
            $this->http = HttpClient::create(['timeout' => 2, 'max_duration' => 4, 'max_redirects' => 0]);
            match ($phase) {
                'admit' => $this->admit(),
                'settle' => $this->settle(),
                'late' => $this->late(),
                default => throw new RuntimeException('Unknown journey phase.'),
            };
            $kernel->shutdown();
            echo "PASS RU/EN business journey ($phase).\n";
        } catch (Throwable $failure) {
            fwrite(STDERR, sprintf("Business journey failed (%s: %s; %s at %s:%d).\n",
                $phase, $this->step, $failure::class, basename($failure->getFile()), $failure->getLine()));
            exit(1);
        }
    }

    private function admit(): void
    {
        $this->step = 'fixture and failed CMS refresh';
        $items = Fixture::items();
        $items[2]['startsAt'] = gmdate('Y-m-d\TH:i:s\Z', time() + 172800);
        $items[2]['registrationOpensAt'] = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
        foreach (self::LATE_EVENTS as $id) {
            $items[] = array_replace($items[2], ['id' => $id, 'capacity' => 2]);
        }
        $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'journey-test-read-key');
        self::check('applied' === (new ContentSynchronizer($this->db, $consumer, new SnapshotStore($this->db)))->once());
        $this->cmsUnavailable();

        foreach (self::LOCALES as $locale) {
            $this->step = "register and consume Mailpit proof ($locale)";
            $email = self::email($locale);
            $this->browser->restart();
            $this->request('POST', '/api/identity/registrations', 202, ['name' => 'Journey '.$locale, 'email' => $email,
                'password' => 'journey registration placeholder', 'locale' => $locale], $this->csrf());
            $this->step = "relay and SMTP send verification ($locale)";
            $this->command('app:background:relay-once');
            $this->command('app:notifications:consume', '--once');
            self::check('sent' === $this->db->fetchOne("SELECT stage FROM public.notification_delivery WHERE recipient = ? AND kind = 'identity.verify_email'", [$email]));
            $this->step = "retrieve localized proof from Mailpit ($locale)";
            $this->waitFor(fn (): bool => 1 === \count($this->mail($email)));
            $messages = $this->mail($email);
            $message = $this->http->request('GET', 'http://mailpit:8025/api/v1/message/'.$messages[0]['ID'])->toArray();
            $subject = 'ru' === $locale ? 'Подтвердите адрес электронной почты EventHub' : 'Confirm your EventHub email address';
            self::check($subject === $message['Subject'] && 1 === preg_match("~/$locale/verify-email#proof=([A-Za-z0-9_-]{43})~", $message['Text'], $proof));
            $this->step = "consume Mailpit proof through HTTP ($locale)";
            $this->request('POST', '/api/identity/email-verifications', 204, [
                'proof' => $proof[1], 'password' => getenv('JOURNEY_ACCOUNT_PASSWORD'),
            ], $this->csrf());
            self::check(1 === $this->db->fetchOne(<<<'SQL'
                SELECT count(*) FROM public.identity_account a JOIN public.identity_proof p ON p.account_id = a.id
                WHERE a.email_key = ? AND a.locale = ? AND a.email_verified_at IS NOT NULL AND p.consumed_at IS NOT NULL
                SQL, [$email, $locale]));

            $this->step = "accept and replay a paid order on last good snapshot ($locale)";
            $headers = $this->login($locale) + ['HTTP_IDEMPOTENCY_KEY' => "journey-order-$locale"];
            $order = ['eventId' => Fixture::EVENT, 'confirmedPriceMinor' => 19900,
                'participants' => [['name' => 'Journey '.$locale, 'email' => $email]]];
            $accepted = $this->request('POST', '/api/orders', 201, $order, $headers);
            $replayed = $this->request('POST', '/api/orders', 201, $order, $headers);
            self::check($accepted === $replayed && 'held' === $accepted['state']['status']);
            $this->assertPlaces($accepted['orderId'], 'held');
        }

        $this->step = 'publish original payment jobs before broker restart';
        $this->command('app:background:relay-once');
        self::check(2 === $this->db->fetchOne("SELECT count(*) FROM public.background_outbox WHERE message_type = 'payment.create' AND published_at IS NOT NULL"));
        $this->assertLedger(0, 0);
    }

    private function settle(): void
    {
        $this->step = 'retained holds and lost gateway creation responses after broker restart';
        $this->cmsUnavailable();
        $orders = $this->db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT a.locale, b.id AS order_id, p.id AS creation_id, p.provider_key
            FROM public.booking_order b JOIN public.identity_account a ON a.id = b.owner_id
            JOIN public.payment_creation p ON p.order_id = b.id ORDER BY a.locale DESC
            SQL);
        self::check(self::LOCALES === array_keys($orders));
        $this->assertLedger(0, 0);
        $this->chaos(true);
        foreach ($orders as $order) {
            $this->assertPlaces($order['order_id'], 'held');
            $this->command('app:payments:consume', '--once');
        }
        $ledger = $this->assertLedger(2, 0);
        $payments = [];
        foreach ($orders as $locale => $order) {
            $payments[$locale] = self::providerId($ledger['payments'], 'order_id', $order['order_id']);
            $state = $this->db->fetchAssociative('SELECT stage, provider_id, provider_key FROM public.payment_creation WHERE id = ?', [$order['creation_id']]);
            self::check(['stage' => 'started', 'provider_id' => null, 'provider_key' => $order['provider_key']] === $state);
            $this->assertUnknown('payment.create', $order['creation_id']);
            $this->assertPlaces($order['order_id'], 'held');
        }
        $this->chaos(false);

        $this->step = 'provider capture, reversed authentic delivery and payment replay';
        foreach ($payments as $payment) {
            $this->gateway('POST', "/v1/test/payments/$payment/succeed");
        }
        $events = [];
        foreach ($payments as $locale => $payment) {
            $events[$locale] = $this->capture('payment.succeeded', $payment);
        }
        self::check(0 === $this->db->fetchOne('SELECT count(*) FROM public.payment_gateway_inbox'));
        foreach ($orders as $order) {
            $this->assertPlaces($order['order_id'], 'held');
        }
        foreach (array_reverse($events) as $event) {
            $this->deliver($event);
        }
        self::check([$events['en']['id'], $events['ru']['id']] === $this->db->fetchFirstColumn(
            'SELECT event_id FROM public.payment_gateway_inbox ORDER BY accepted_at, event_id'));
        $this->drainPayments(static fn (Connection $db): bool => 2 === $db->fetchOne(
            "SELECT count(*) FROM public.payment_creation WHERE stage = 'verified' AND provider_status = 'succeeded'")
            && 2 === self::completedWebhooks($db));
        foreach ($orders as $locale => $order) {
            self::check(['provider_id' => $payments[$locale], 'provider_key' => $order['provider_key']] === $this->db->fetchAssociative(
                'SELECT provider_id, provider_key FROM public.payment_creation WHERE id = ?', [$order['creation_id']]));
            $this->assertPlaces($order['order_id'], 'confirmed');
        }
        $this->assertLedger(2, 0);

        $this->step = 'cancel while SMTP is slow';
        $this->command('app:background:relay-once');
        $this->http->request('POST', self::TOXIC, ['json' => [
            'name' => 'journey-slow-mail', 'type' => 'latency', 'stream' => 'downstream', 'attributes' => ['latency' => 4000],
        ]])->getContent();
        $notification = self::console('app:notifications:consume', '--once');
        $started = microtime(true);
        $notification->start();
        try {
            $this->waitFor(fn (): bool => 1 === $this->db->fetchOne("SELECT count(*) FROM public.background_delivery WHERE consumer = 'notification' AND stage = 'processing'"));
            foreach ($orders as $locale => $order) {
                $headers = $this->login($locale) + ['HTTP_IDEMPOTENCY_KEY' => "journey-cancel-$locale"];
                $path = '/api/orders/'.$order['order_id'].'/cancellations';
                $body = ['scope' => 'whole'];
                $cancelled = $this->request('POST', $path, 200, $body, $headers);
                self::check('processing' === $cancelled['refund']['status'] && $cancelled === $this->request('POST', $path, 200, $body, $headers));
                $this->assertPlaces($order['order_id'], 'cancelled');
                self::check(1 === $this->db->fetchOne('SELECT count(*) FROM public.booking_cancellation WHERE order_id = ?', [$order['order_id']]));
            }
            self::check($notification->isRunning());
            $this->assertLedger(2, 0);

            $this->step = 'lost refund responses, provider ledger and released places during slow SMTP';
            $this->command('app:background:relay-once');
            $this->chaos(true);
            foreach ($orders as $_) {
                $this->command('app:payments:consume', '--once');
            }
            $ledger = $this->assertLedger(2, 2);
            self::check($notification->isRunning());
            $refunds = [];
            foreach ($orders as $locale => $order) {
                $refunds[$locale] = $this->db->fetchAssociative('SELECT id, provider_key, stage, amount_minor, provider_refund_id FROM public.payment_refund WHERE payment_id = ?', [$order['creation_id']]);
                $refund = $refunds[$locale];
                self::check('started' === $refund['stage'] && null === $refund['provider_refund_id'] && 19900 === $refund['amount_minor']);
                $this->assertUnknown('payment.refund', $refund['id']);
                $this->assertPlaces($order['order_id'], 'cancelled');
            }
            $this->chaos(false);
            self::check(0 === $notification->wait() && microtime(true) - $started >= 20 && microtime(true) - $started < 31);
        } finally {
            $notification->stop(0);
            $this->http->request('DELETE', self::TOXIC.'/journey-slow-mail')->getContent();
        }

        $this->step = 'refund reconciliation, delayed payment redelivery and local/provider final state';
        $refundIds = [];
        foreach ($payments as $locale => $paymentId) {
            $refundIds[$locale] = self::providerId($ledger['refunds'], 'payment_id', $paymentId);
            $this->deliver($this->capture('refund.succeeded', $refundIds[$locale]));
            $this->deliver($events[$locale]);
        }
        $this->drainPayments(static fn (Connection $db): bool => 2 === $db->fetchOne(
            "SELECT count(*) FROM public.payment_refund WHERE stage = 'succeeded'") && 4 === self::completedWebhooks($db));
        foreach ($orders as $locale => $order) {
            self::check(['provider_refund_id' => $refundIds[$locale], 'provider_key' => $refunds[$locale]['provider_key'], 'amount_minor' => 19900]
                === $this->db->fetchAssociative('SELECT provider_refund_id, provider_key, amount_minor FROM public.payment_refund WHERE id = ?', [$refunds[$locale]['id']]));
            $refunded = $this->gateway('GET', '/v1/refunds/'.$refundIds[$locale]);
            self::check($refundIds[$locale] === $refunded['id'] && $payments[$locale] === $refunded['payment_id']
                && 'succeeded' === $refunded['status'] && ['value' => '199.00', 'currency' => 'RUB'] === $refunded['amount']);
            $this->assertPlaces($order['order_id'], 'cancelled');
        }
        self::check(4 === $this->db->fetchOne('SELECT count(*) FROM public.payment_gateway_inbox'));
        self::check(0 === $this->db->fetchOne('SELECT count(*) FROM public.booking_registration_period WHERE ended_at IS NULL'));
        self::check(4 === $this->db->fetchOne('SELECT count(*) FROM public.command_receipt WHERE result_id IN
            (SELECT id FROM public.booking_order UNION ALL SELECT id FROM public.booking_cancellation)'));
        $this->assertLedger(2, 2);

        $this->step = 'localized completion mail per owner';
        $this->command('app:background:relay-once');
        for ($index = 0; $index < 5; ++$index) {
            $this->command('app:notifications:consume', '--once');
        }
        foreach (self::LOCALES as $locale) {
            $subjects = array_column($this->mail(self::email($locale)), 'Subject');
            self::check(4 === \count($subjects) && [] === array_diff('ru' === $locale
                ? ['Подтвердите адрес электронной почты EventHub', 'Оплата подтверждена, места закреплены', 'Запись на мероприятие отменена', 'Возврат выполнен']
                : ['Confirm your EventHub email address', 'Payment confirmed; places secured', 'Event registration cancelled', 'Your refund is complete'], $subjects));
        }
    }

    private function late(): void
    {
        $this->step = 'admit two independent paid groups and create pending provider payments';
        $orders = [];
        foreach (self::LATE_EVENTS as $locale => $event) {
            $orders[$locale] = $this->placeLateGroup($locale, $event, "journey-late-$locale");
            $this->assertPlaces($orders[$locale], 'held', 2);
        }
        $this->drainPayments(static fn (Connection $db): bool => 4 === $db->fetchOne(
            'SELECT count(*) FROM public.payment_creation WHERE provider_id IS NOT NULL'));
        $ledger = $this->assertLedger(4, 2);
        $payments = [];
        foreach ($orders as $locale => $order) {
            $payments[$locale] = self::providerId($ledger['payments'], 'order_id', $order);
        }

        $this->step = 'release both groups through the production expiry scheduler and worker';
        foreach ($orders as $order) {
            // Age only the isolated test holds; the worker, gateway and system clock stay real.
            self::check(1 === $this->db->executeStatement(<<<'SQL'
                UPDATE public.booking_order SET created_at = statement_timestamp() - INTERVAL '901 seconds',
                    hold_expires_at = statement_timestamp() - INTERVAL '1 second'
                WHERE id = ? AND status = 'held'
                SQL, [$order]));
        }
        $this->command('app:booking:schedule-expiry');
        $this->command('app:background:relay-once');
        foreach ($orders as $_) {
            $this->command('app:booking:consume-expiry', '--once');
        }
        foreach ($orders as $order) {
            $this->assertPlaces($order, 'expired', 2);
        }
        $competitor = $this->placeLateGroup('en', self::LATE_EVENTS['ru'], 'journey-competing-group');
        $this->assertPlaces($competitor, 'held', 2);

        $this->step = 'capture both late payments and replay the original signed webhooks';
        foreach ($payments as $payment) {
            $this->gateway('POST', "/v1/test/payments/$payment/succeed");
            $event = $this->capture('payment.succeeded', $payment);
            $this->deliver($event);
            $this->deliver($event);
        }
        $this->drainPayments(static fn (Connection $db): bool => 6 === self::completedWebhooks($db));
        $this->assertPlaces($orders['en'], 'confirmed', 2);
        $this->assertPlaces($orders['ru'], 'expired', 2);
        $this->assertPlaces($competitor, 'held', 2);
        self::check(6 === $this->db->fetchOne('SELECT count(*) FROM public.payment_gateway_inbox'));
        self::check([['reason' => 'compensation', 'amount_minor' => 39800]] === $this->db->fetchAllAssociative(
            'SELECT reason, amount_minor FROM public.payment_refund WHERE provider_payment_id = ?', [$payments['ru']]));
        self::check(0 === $this->db->fetchOne('SELECT count(*) FROM public.payment_refund WHERE provider_payment_id = ?', [$payments['en']]));

        $this->step = 'settle the full compensation and verify the single provider refund';
        $this->drainPayments(static fn (Connection $db): bool => 1 === $db->fetchOne(
            "SELECT count(*) FROM public.payment_refund WHERE reason = 'compensation' AND provider_refund_id IS NOT NULL"));
        $refundId = self::providerId($this->assertLedger(5, 3)['refunds'], 'payment_id', $payments['ru']);
        $this->deliver($this->capture('refund.succeeded', $refundId));
        $this->drainPayments(static fn (Connection $db): bool => 7 === self::completedWebhooks($db));
        $refund = $this->gateway('GET', '/v1/refunds/'.$refundId);
        self::check($refund['payment_id'] === $payments['ru'] && 'succeeded' === $refund['status']
            && ['value' => '398.00', 'currency' => 'RUB'] === $refund['amount']);
        self::check('succeeded' === $this->db->fetchOne('SELECT stage FROM public.payment_refund WHERE provider_refund_id = ?', [$refundId]));
        $this->verifyLateMailAfterSmtpRecovery($orders['ru']);
        $this->assertPlaces($orders['en'], 'confirmed', 2);
        $this->assertPlaces($orders['ru'], 'expired', 2);
        $this->assertLedger(5, 3);
    }

    private function verifyLateMailAfterSmtpRecovery(string $orderId): void
    {
        $this->step = 'SMTP unavailable keeps the exact compensation notice queued';
        $recipient = self::email('ru');
        $subject = 'Место уже занято — деньги вернутся';
        $intent = $this->db->fetchFirstColumn(<<<'SQL'
            SELECT o.id FROM public.notification_delivery n JOIN public.background_outbox o ON o.reference_id = n.id
            WHERE n.cause = ? AND n.subject = ? AND n.recipient = ? AND o.delivery_intent_id IS NULL
            SQL, ['booking-late-unavailable:'.$orderId, $subject, $recipient]);
        self::check(1 === \count($intent));
        $id = $intent[0];
        $stage = fn (): mixed => $this->db->fetchOne(
            "SELECT stage FROM public.background_delivery WHERE consumer = 'notification' AND intent_id = ?", [$id]);
        $hasMail = fn (): bool => \in_array($subject, array_column($this->mail($recipient), 'Subject'), true);
        $consume = function () use ($stage): mixed {
            $this->command('app:background:relay-once');
            $this->command('app:notifications:consume', '--once');

            return $stage();
        };
        $proxy = 'http://toxiproxy:8474/proxies/smtp';
        try {
            $this->http->request('POST', $proxy, ['json' => ['enabled' => false]])->getContent();
            $this->waitFor(static fn (): bool => 'retry_wait' === $consume());
            self::check(!$hasMail());
        } finally {
            $this->http->request('POST', $proxy, ['json' => ['enabled' => true]])->getContent();
        }
        $this->step = 'SMTP restored delivers the original notice through the normal retry';
        $this->waitFor(static fn (): bool => 'completed' === $consume());
        $this->waitFor($hasMail);
        self::check(1 === \count(array_filter(array_column($this->mail($recipient), 'Subject'),
            static fn (string $value): bool => $subject === $value)));
    }

    private function placeLateGroup(string $locale, string $event, string $key): string
    {
        $headers = $this->login($locale) + ['HTTP_IDEMPOTENCY_KEY' => $key];
        $order = $this->request('POST', '/api/orders', 201, ['eventId' => $event, 'confirmedPriceMinor' => 19900,
            'participants' => [
                ['name' => 'Journey guest one', 'email' => "$key-one@example.test"],
                ['name' => 'Journey guest two', 'email' => "$key-two@example.test"],
            ],
        ], $headers);

        return $order['orderId'];
    }

    private function cmsUnavailable(): void
    {
        $command = self::console('app:content:sync');
        self::check(1 === $command->run() && ['result' => 'upstream_unavailable'] === json_decode($command->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        self::check(1 === $this->db->fetchOne('SELECT generation FROM public.content_sync_state WHERE id = 1'));
    }

    private function assertPlaces(string $orderId, string $status, int $count = 1): void
    {
        self::check($status === $this->db->fetchOne('SELECT status FROM public.booking_order WHERE id = ?', [$orderId]));
        self::check(array_fill(0, $count, $status) === $this->db->fetchFirstColumn('SELECT status FROM public.booking_registration WHERE order_id = ?', [$orderId]));
    }

    private function assertUnknown(string $type, string $id): void
    {
        self::check(['stage' => 'retry_wait', 'error_code' => 'external_outcome_unknown'] === $this->db->fetchAssociative(<<<'SQL'
            SELECT d.stage, d.error_code
            FROM public.background_delivery d JOIN public.background_outbox o ON o.id = d.intent_id
            WHERE o.message_type = ? AND o.reference_id = ? AND d.consumer = 'payment'
            SQL, [$type, $id]));
    }

    private function assertLedger(int $payments, int $refunds): array
    {
        $ledger = $this->gateway('GET', '/_admin/state', false);
        self::check($payments === \count($ledger['payments']) && $refunds === \count($ledger['refunds']));

        return $ledger;
    }

    private static function providerId(array $entries, string $field, string $value): string
    {
        $matching = array_values(array_filter($entries, static fn (array $entry): bool => ($entry['metadata'][$field] ?? $entry[$field] ?? null) === $value));
        self::check(1 === \count($matching) && \is_string($matching[0]['id']));

        return $matching[0]['id'];
    }

    private function capture(string $type, string $providerId): array
    {
        $event = null;
        $this->waitFor(static function () use ($type, $providerId, &$event): bool {
            foreach (glob('/webhooks/*.json') ?: [] as $path) {
                $candidate = json_decode((string) file_get_contents($path), true);
                $body = json_decode($candidate['body'] ?? '', true);
                if ($type === ($body['event'] ?? null) && $providerId === ($body['object']['id'] ?? null)) {
                    $event = $candidate;

                    return true;
                }
            }

            return false;
        });

        return $event;
    }

    private function deliver(array $event): void
    {
        $this->browser->restart();
        $this->browser->request('POST', self::API.'/webhooks/gateway', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_EVENT_ID' => $event['id'], 'HTTP_X_GATEWAY_SIGNATURE' => $event['signature'],
        ], content: $event['body']);
        self::check(204 === $this->browser->getResponse()->getStatusCode());
    }

    private function drainPayments(Closure $done): void
    {
        $this->waitFor(function () use ($done): bool {
            $this->command('app:background:relay-once');
            $this->command('app:payments:consume', '--once');

            return $done($this->db);
        });
    }

    private static function completedWebhooks(Connection $db): int
    {
        return $db->fetchOne(<<<'SQL'
            SELECT count(*) FROM public.background_delivery d JOIN public.background_outbox o ON o.id = d.intent_id
            WHERE d.consumer = 'payment' AND d.stage = 'completed' AND o.message_type = 'payment.gateway_event'
            SQL);
    }

    private function waitFor(Closure $condition): void
    {
        $deadline = microtime(true) + 10;
        do {
            if ($condition()) {
                return;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);
        self::check(false);
    }

    private function chaos(bool $timeout): void
    {
        $this->http->request('PUT', getenv('GATEWAY_API_URL').'/_admin/chaos', [
            'json' => ['timeout_rate' => $timeout ? 1 : 0, 'timeout_commit_rate' => 1, 'hang_seconds' => 5],
        ])->getContent();
    }

    private function gateway(string $method, string $path, bool $authenticate = true): array
    {
        $options = $authenticate ? ['auth_basic' => [getenv('GATEWAY_SHOP_ID'), getenv('GATEWAY_SECRET')]] : [];

        return $this->http->request($method, getenv('GATEWAY_API_URL').$path, $options)->toArray();
    }

    private function mail(string $recipient): array
    {
        $response = $this->http->request('GET', 'http://mailpit:8025/api/v1/messages')->toArray();

        return array_values(array_filter($response['messages'], static fn (array $message): bool => [$recipient] === array_column($message['To'], 'Address')));
    }

    private static function email(string $locale): string
    {
        return "owner-$locale@journey.example.test";
    }

    private function csrf(): array
    {
        return ['HTTP_X_CSRF_TOKEN' => $this->request('GET', '/api/csrf', 200)['token']];
    }

    private function login(string $locale): array
    {
        $this->browser->restart();
        $session = $this->request('POST', '/api/identity/session', 200,
            ['email' => self::email($locale), 'password' => getenv('JOURNEY_ACCOUNT_PASSWORD')], $this->csrf());

        return ['HTTP_X_CSRF_TOKEN' => $session['csrf']['token']];
    }

    private function request(string $method, string $path, int $status, ?array $body = null, array $headers = []): array
    {
        $this->browser->request($method, self::API.$path, server: $headers + ['HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/json'],
            content: null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));
        $response = $this->browser->getResponse();
        if ($status !== $response->getStatusCode()) {
            fwrite(STDERR, sprintf("Expected HTTP %d, got %d.\n", $status, $response->getStatusCode()));
            self::check(false);
        }

        $content = $response->getContent();

        return '' === $content ? [] : json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    }

    private function command(string ...$args): void
    {
        self::check(0 === self::console(...$args)->run());
    }

    private static function console(string ...$args): Process
    {
        return new Process([PHP_BINARY, 'bin/console', ...$args, '--no-interaction'], dirname(__DIR__, 2), timeout: 35);
    }

    private static function check(bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException('Journey assertion failed.');
        }
    }
}

(new BusinessJourney())->run($argv[1] ?? '');
