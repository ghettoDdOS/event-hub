<?php

declare(strict_types=1);

use App\Integration\FeatureFlags\UnleashFlags;
use App\Kernel;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Module\Identity\Service\AccountAccess;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/bootstrap.php';

$mode = $argv[1] ?? '';
$phase = $argv[2] ?? '';
$step = 'isolated test configuration';
$check = static function (bool $condition): void {
    if (!$condition) {
        throw new RuntimeException('Unleash booking assertion failed.');
    }
};

try {
    $check('test' === getenv('APP_ENV') && \in_array($phase, ['off', 'outage'], true)
        && str_contains((string) getenv('TEST_DATABASE_URL'), '@api-db:5432/eventhub_flag_test?'));
    $password = (string) getenv('ACCEPTANCE_ACCOUNT_PASSWORD');
    $check(\strlen($password) >= 32);
    $kernel = new Kernel('test', false);
    $kernel->boot();
    $db = $kernel->getContainer()->get('test.service_container')->get(Connection::class);
    $browser = new KernelBrowser($kernel);
    $browser->disableReboot();
    $http = HttpClient::create(['timeout' => 2, 'max_duration' => 3, 'max_redirects' => 0]);
    $base = 'https://api.eventhub.example.test/api/';
    $email = "owner-$phase@flag-test.example.test";
    $flagsUrl = (string) getenv('UNLEASH_API_URL');
    $flagEnabled = static function (string $id, string $cache) use ($db, $http, $flagsUrl): bool {
        $account = (new AccountAccess($db, new NativePasswordHasher()))->current($id, 1)
            ?? throw new RuntimeException('Missing test account.');
        $flags = new UnleashFlags($http, $flagsUrl, (string) getenv('UNLEASH_API_TOKEN'), getenv('UNLEASH_CACHE_DIR').'/'.$cache);

        return $flags->enabled('eventhub.probe.all', $account);
    };
    $request = static function (string $method, string $path, int $expected, array $headers = [], ?array $body = null) use ($browser, $base, $check): array {
        $browser->request($method, $base.$path, server: $headers, content: null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));
        $response = $browser->getResponse();
        if ($expected !== $response->getStatusCode()) {
            fwrite(STDERR, sprintf("Expected HTTP %d, got %d.\n", $expected, $response->getStatusCode()));
            $check(false);
        }

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    };
    $operation = static fn (): array|false => $db->fetchAssociative(<<<'SQL'
        SELECT p.id, p.order_id, p.provider_id, p.provider_key, p.stage, p.provider_status, p.amount_minor,
               o.id AS intent_id, o.published_at IS NOT NULL AS published, d.stage AS delivery_stage,
               b.status AS booking_status
        FROM public.payment_creation p
        JOIN public.booking_order b ON b.id = p.order_id
        JOIN public.identity_account a ON a.id = b.owner_id
        JOIN public.background_outbox o ON o.message_type = 'payment.create' AND o.reference_id = p.id
        LEFT JOIN public.background_delivery d ON d.intent_id = o.id AND d.consumer = 'payment'
        WHERE a.email_key = ?
        SQL, [$email]);

    if ('accept' === $mode) {
        $step = 'booking fixture snapshot';
        if ('off' === $phase) {
            $items = Fixture::items();
            $items[2]['startsAt'] = gmdate('Y-m-d\TH:i:s\Z', time() + 86400);
            $items[2]['registrationOpensAt'] = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
            $consumer = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'flag-test-read-key');
            $check('applied' === (new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once());
        }
        $seed = static function (string $email) use ($db, $password): string {
            $id = $db->fetchOne(<<<'SQL'
                INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
                VALUES (?, ?, 'Flag probe', ?, 'en', statement_timestamp()) RETURNING id
                SQL, [$email, $email, password_hash($password, PASSWORD_ARGON2ID)]);
            $db->executeStatement("INSERT INTO public.identity_account_role (account_id, role) VALUES (?, 'participant')", [$id]);

            return $id;
        };
        $owner = $seed($email);
        $login = static function (string $email) use ($request, $password): array {
            $browserHeaders = ['HTTP_ORIGIN' => 'https://eventhub.example.test', 'CONTENT_TYPE' => 'application/json'];
            $csrf = $request('GET', 'csrf', 200)['token'];
            $session = $request('POST', 'identity/session', 200, $browserHeaders + ['HTTP_X_CSRF_TOKEN' => $csrf], [
                'email' => $email,
                'password' => $password,
            ]);

            return $browserHeaders + ['HTTP_X_CSRF_TOKEN' => $session['csrf']['token']];
        };
        $step = 'live flag before admission and HTTP access checks';
        $check($flagEnabled($owner, "$phase-accept"));
        $headers = $login($email);
        $accepted = $request('POST', 'orders', 201, $headers + ['HTTP_IDEMPOTENCY_KEY' => "flag-test-$phase"], [
            'eventId' => Fixture::EVENT,
            'confirmedPriceMinor' => 19900,
            'participants' => [['name' => 'Flag fixture attendee', 'email' => "attendee-$phase@flag-test.example.test"]],
        ]);
        $original = $operation();
        $check(false !== $original && $accepted['orderId'] === $original['order_id'] && 'planned' === $original['stage']
            && false === $original['published'] && null === $original['provider_id']);
        $orderPath = 'orders/'.$original['order_id'];
        $participantsPath = 'events/'.Fixture::EVENT.'/participants';
        $request('GET', $orderPath, 200);
        $request('GET', $participantsPath, 403);

        $browser->restart();
        $otherEmail = "unrelated-$phase@flag-test.example.test";
        $check($flagEnabled($seed($otherEmail), "$phase-accept"));
        $headers = $login($otherEmail);
        $request('GET', $orderPath, 404);
        $request('GET', $participantsPath, 403);
        $request('POST', 'admin/operations/'.$original['id'].'/retry', 403, $headers + ['HTTP_IDEMPOTENCY_KEY' => "denied-$phase"]);
        $check($operation() === $original);
    } else {
        $check('complete' === $mode);
        $step = 'flag unavailable or disabled before delivery';
        $original = $operation();
        $check(false !== $original && 'planned' === $original['stage'] && false === $original['published']);
        $owner = $db->fetchOne('SELECT id FROM public.identity_account WHERE email_key = ?', [$email]);
        $check(\is_string($owner) && !$flagEnabled($owner, "$phase-cold"));

        $step = 'relay and payment consumer';
        $console = static function (string ...$args) use ($check): void {
            $worker = new Process([PHP_BINARY, 'bin/console', ...$args, '--no-interaction'], dirname(__DIR__, 2), timeout: 15);
            $check(0 === $worker->run());
        };
        $console('app:background:relay-once');
        $console('app:payments:consume', '--once');
        $step = 'SQL and provider ledger';
        $final = $operation();
        $check(false !== $final && $original['id'] === $final['id'] && $original['intent_id'] === $final['intent_id']
            && $original['provider_key'] === $final['provider_key'] && $original['amount_minor'] === $final['amount_minor']
            && true === $final['published'] && 'completed' === $final['delivery_stage'] && 'verified' === $final['stage']
            && 'pending' === $final['provider_status'] && 'held' === $final['booking_status'] && \is_string($final['provider_id']));
        $check(1 === $db->fetchOne("SELECT count(*) FROM public.booking_registration WHERE order_id = ? AND status = 'held'", [$final['order_id']]));
        $gateway = (string) getenv('GATEWAY_API_URL');
        $payment = $http->request('GET', $gateway.'/v1/payments/'.$final['provider_id'], [
            'auth_basic' => [(string) getenv('GATEWAY_SHOP_ID'), (string) getenv('GATEWAY_SECRET')],
        ])->toArray();
        $summary = $http->request('GET', $gateway.'/_admin/summary')->toArray();
        $check($final['provider_id'] === $payment['id'] && $final['order_id'] === $payment['metadata']['order_id']
            && '199.00' === $payment['amount']['value'] && 'RUB' === $payment['amount']['currency']
            && ('off' === $phase ? 1 : 2) === $summary['payments_total']);
    }
    $kernel->shutdown();
    echo "PASS Unleash booking $mode ($phase).\n";
} catch (Throwable) {
    fwrite(STDERR, "Unleash booking probe failed ($step).\n");
    exit(1);
}
