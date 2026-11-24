<?php

declare(strict_types=1);

use App\Integration\Mail\NotificationSmtp;
use App\Integration\Messaging\BackgroundAmqp;
use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\Repository\Delivery;
use App\Module\Background\Repository\Outbox;
use App\Module\Background\Service\Consumer;
use App\Module\Background\Service\Relay;
use App\Module\Notification\DTO\Notification;
use App\Module\Notification\DTO\ProofLink;
use App\Module\Notification\Service\ExpiredProofCleanup;
use App\Module\Notification\Service\NotificationQueue;
use App\Module\Notification\Service\NotificationSender;
use App\Module\Notification\Service\ProofKeys;
use App\Tests\Support\BackgroundProbe;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

beforeEach(function (): void {
    expect(getenv('API_TEST_INFRASTRUCTURE'))->toBe('1');
});

it('atomically keeps the first notification and only persists the proof link as ciphertext', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect(class_exists(NotificationQueue::class))->toBeTrue();
    $queue = new NotificationQueue($db, new Outbox($db), new ProofKeys('first', ['first' => base64_encode(random_bytes(32))]));
    $cause = 'notification-test-'.bin2hex(random_bytes(12));
    $link = 'https://web.example.test/verify#proof='.bin2hex(random_bytes(32));
    $proof = new ProofLink($link, new DateTimeImmutable('+1 hour'));

    $db->beginTransaction();
    try {
        $first = new Notification($cause, 'proof@example.test', 'verify', 'ru', 1, 'First version', 'First body', $proof);
        $id = $queue->enqueue($first);
        expect($queue->enqueue(new Notification($cause, 'proof@example.test', 'verify', 'en', 2, 'Changed', 'Changed body', $proof)))->toBe($id);

        $row = $db->fetchAssociative(<<<'SQL'
            SELECT locale, template_version, subject, body, proof_key_id,
                encode(proof_ciphertext, 'hex') AS ciphertext
            FROM public.notification_delivery WHERE id = ?
            SQL, [$id]);
        expect($row)->toMatchArray([
            'locale' => 'ru',
            'template_version' => 1,
            'subject' => 'First version',
            'body' => 'First body',
            'proof_key_id' => 'first',
        ]);
        expect($row['ciphertext'])->toBeString()->not->toBeEmpty();
        expect(hex2bin($row['ciphertext']))->not->toContain($link);
        expect($db->fetchAllAssociative('SELECT message_type, schema_version FROM public.background_outbox WHERE reference_id = ?', [$id]))
            ->toBe([['message_type' => 'notification.send', 'schema_version' => 1]]);
    } finally {
        $db->rollBack();
    }

    expect($db->fetchOne('SELECT id FROM public.notification_delivery WHERE cause = ?', [$cause]))->toBeFalse();
    expect($db->fetchOne('SELECT id FROM public.background_outbox WHERE reference_id = ?', [$id]))->toBeFalse();
    expect(fn () => $queue->enqueue($first))->toThrow(LogicException::class);
});

it('retries an SMTP timeout without changing the UTF-8 recipient, snapshot or proof', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect(class_exists(NotificationSender::class))->toBeTrue();
    $outbox = new Outbox($db);
    $delivery = new Delivery($db);
    $amqp = new BackgroundAmqp(BackgroundProbe::dsn());
    $amqp->setup();
    $relay = new Relay($outbox, $amqp);
    $consumer = new Consumer($db, $delivery, $outbox, $amqp);
    $oldKey = base64_encode(random_bytes(32));
    $producer = new NotificationQueue($db, $outbox, new ProofKeys('old', ['old' => $oldKey]));
    $rotated = new ProofKeys('new', ['old' => $oldKey, 'new' => base64_encode(random_bytes(32))]);
    $http = HttpClient::create(['timeout' => 3, 'max_duration' => 5]);
    $toxics = 'http://toxiproxy:8474/proxies/smtp/toxics';
    $smtp = new class($http, $toxics, $db) extends EsmtpTransport {
        public bool $dataEnded = false;
        public bool $usedSmtpUtf8 = false;

        public function __construct(private HttpClientInterface $http, private string $toxics, private Connection $db)
        {
            parent::__construct('smtp', 1025, false, stream: (new SocketStream())->setTimeout(0.7));
        }

        public function executeCommand(string $command, array $codes): string
        {
            if (str_starts_with($command, 'MAIL FROM:')) {
                $this->usedSmtpUtf8 = str_ends_with($command, " SMTPUTF8\r\n");
            }
            if ("\r\n.\r\n" === $command) {
                expect($this->db->isTransactionActive())->toBeFalse();
                expect(session_status())->not->toBe(PHP_SESSION_ACTIVE);
                $this->http->request('POST', $this->toxics, ['json' => [
                    'name' => 'notification-final-reply',
                    'type' => 'latency',
                    'stream' => 'downstream',
                    'attributes' => ['latency' => 3000],
                ]])->getContent();
                $this->dataEnded = true;
            }

            return parent::executeCommand($command, $codes);
        }
    };
    $beforeRotation = new NotificationSender($db, $delivery, new ProofKeys('old', ['old' => $oldKey]), $smtp, new RequestStack(), 'sender@example.test');
    $afterRotation = new NotificationSender($db, $delivery, $rotated, NotificationSmtp::create('smtp://smtp:1025'), new RequestStack(), 'sender@example.test');
    $marker = 'notification-'.bin2hex(random_bytes(12));
    $link = 'https://web.example.test/verify#proof='.bin2hex(random_bytes(32));
    $proof = new ProofLink($link, new DateTimeImmutable('+1 hour'));
    $notice = new Notification($marker, 'Имя.Тест+Событие@xn--d1acufc.xn--p1ai', 'verify', 'ru', 1, $marker, 'Original snapshot', $proof);
    $id = $db->transactional(static fn (): string => $producer->enqueue($notice));
    $original = $outbox->claim('notification-test-relay', 1, 30)[0];
    $broker = BackgroundProbe::queue('eventhub.background.notification');
    $received = static fn (): array => array_values(array_filter(
        $http->request('GET', 'http://mailpit:8025/api/v1/messages')->toArray()['messages'],
        static fn (array $message): bool => $message['Subject'] === $marker,
    ));

    try {
        expect($original->referenceId)->toBe($id);
        expect($relay->publish($original))->toBeTrue();
        $wire = $broker->get();
        expect($wire?->getBody())->toContain($id)->not->toContain($link, $notice->recipient, $marker);
        $broker->nack($wire->getDeliveryTag(), AMQP_REQUEUE);
        expect($consumer->tick('notification', 'notification-first', ['notification.send:1' => $beforeRotation->send(...)]))->toBeTrue();
        expect($smtp->dataEnded)->toBeTrue()
            ->and($smtp->usedSmtpUtf8)->toBeTrue();
        expect($received())->toHaveCount(1);
        expect($db->fetchAssociative('SELECT stage, error_code FROM public.background_delivery WHERE intent_id = ?', [$original->id]))
            ->toBe(['stage' => 'retry_wait', 'error_code' => 'external_outcome_unknown']);
        expect($db->fetchOne('SELECT proof_key_id FROM public.notification_delivery WHERE id = ?', [$id]))->toBe('old');
        $http->request('DELETE', $toxics.'/notification-final-reply')->getContent();

        $newProducer = new NotificationQueue($db, $outbox, $rotated);
        expect($db->transactional(static fn (): string => $newProducer->enqueue(
            new Notification($marker, $notice->recipient, 'verify', 'en', 2, 'Different subject', 'Different body', $proof),
        )))->toBe($id);
        $db->executeStatement("UPDATE public.background_delivery SET next_attempt_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE intent_id = ?", [$original->id]);
        $db->executeStatement("UPDATE public.background_outbox SET available_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE delivery_intent_id = ?", [$original->id]);
        $retry = $outbox->claim('notification-test-retry', 1, 30)[0];
        expect($retry->deliveryIntentId)->toBe($original->id);
        expect($relay->publish($retry))->toBeTrue();
        expect($consumer->tick('notification', 'notification-rotated', ['notification.send:1' => $afterRotation->send(...)]))->toBeTrue();
        expect($received())->toHaveCount(2);
        foreach ($received() as $summary) {
            $mail = $http->request('GET', 'http://mailpit:8025/api/v1/message/'.$summary['ID'])->toArray();
            expect($mail['Text'])->toContain('Original snapshot', $link)->not->toContain('Different body');
            expect(array_column($mail['To'], 'Address'))->toBe([$notice->recipient]);
        }
        expect($db->fetchAssociative('SELECT stage, locale, template_version, proof_ciphertext, proof_key_id, proof_expires_at FROM public.notification_delivery WHERE id = ?', [$id]))
            ->toBe(['stage' => 'sent', 'locale' => 'ru', 'template_version' => 1, 'proof_ciphertext' => null, 'proof_key_id' => null, 'proof_expires_at' => null]);
        expect($db->fetchOne('SELECT count(*) FROM public.notification_delivery WHERE cause = ?', [$marker]))->toBe(1);
        expect($db->fetchOne('SELECT stage FROM public.background_delivery WHERE intent_id = ?', [$original->id]))->toBe('completed');
        $db->beginTransaction();
        try {
            $newId = $newProducer->enqueue(new Notification($marker, $notice->recipient, 'reset', 'en', 2, 'New message', 'New body', $proof));
            expect($db->fetchOne('SELECT proof_key_id FROM public.notification_delivery WHERE id = ?', [$newId]))->toBe('new');
        } finally {
            $db->rollBack();
        }
        $records = self::getContainer()->get('monolog.handler.test_capture')->getRecords();
        expect(json_encode($records, JSON_THROW_ON_ERROR))->not->toContain($link, $notice->recipient);
    } finally {
        $http->request('DELETE', $toxics.'/notification-final-reply')->getStatusCode();
        $broker->purge();
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id = ?', [$original->id]);
        $db->executeStatement('DELETE FROM public.background_outbox WHERE reference_id = ?', [$id]);
        $db->executeStatement('DELETE FROM public.notification_delivery WHERE id = ?', [$id]);
    }
});

it('erases expired proof data without SMTP even if no notification worker has run', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect(class_exists(ExpiredProofCleanup::class))->toBeTrue();
    $outbox = new Outbox($db);
    $delivery = new Delivery($db);
    $keys = new ProofKeys('key', ['key' => base64_encode(random_bytes(32))]);
    $queue = new NotificationQueue($db, $outbox, $keys);
    $cause = 'expiry-'.bin2hex(random_bytes(12));
    $enqueue = static fn (string $kind, string $expires): string => $db->transactional(static fn (): string => $queue->enqueue(new Notification(
        $cause, 'proof@example.test', $kind, 'en', 1, $cause, 'Body',
        new ProofLink('https://web.example.test/proof#'.bin2hex(random_bytes(32)), new DateTimeImmutable($expires)),
    )));
    $expired = $enqueue('expired', '-1 second');
    $abandoned = $enqueue('abandoned', '-1 second');
    $expiredWhileQueued = $enqueue('expired-while-queued', '-1 second');
    $fresh = $enqueue('fresh', '+1 hour');

    try {
        $sender = new NotificationSender($db, $delivery, new ProofKeys('', []), Transport::fromDsn('smtp://unused.invalid:1025'), new RequestStack(), 'sender@example.test');
        $intent = $db->fetchOne('SELECT id FROM public.background_outbox WHERE reference_id = ?', [$expiredWhileQueued]);
        $receipt = $delivery->claim('notification', $intent, 'test-worker', 60);
        expect($sender->send(new BackgroundMessage($intent, 'notification.send', 1, $expiredWhileQueued), $receipt))->toBeNull();
        expect($db->fetchOne('SELECT stage FROM public.background_delivery WHERE intent_id = ?', [$intent]))->toBe('completed');
        expect($db->fetchOne('SELECT stage FROM public.notification_delivery WHERE id = ?', [$expiredWhileQueued]))->toBe('expired');

        expect((new ExpiredProofCleanup($db))->run(1))->toBe(1);
        expect((new ExpiredProofCleanup($db))->run(100))->toBe(1);
        expect((new ExpiredProofCleanup($db))->run(100))->toBe(0);
        expect($db->fetchAssociative('SELECT stage, proof_ciphertext, proof_key_id, proof_expires_at FROM public.notification_delivery WHERE id = ?', [$expired]))
            ->toBe(['stage' => 'expired', 'proof_ciphertext' => null, 'proof_key_id' => null, 'proof_expires_at' => null]);
        expect($db->fetchOne('SELECT proof_key_id FROM public.notification_delivery WHERE id = ?', [$fresh]))->toBe('key');

        $intent = $db->fetchOne('SELECT id FROM public.background_outbox WHERE reference_id = ?', [$expired]);
        $receipt = $delivery->claim('notification', $intent, 'test-worker', 60);
        expect($sender->send(new BackgroundMessage($intent, 'notification.send', 1, $expired), $receipt))->toBeNull();
        expect($db->fetchOne('SELECT stage FROM public.background_delivery WHERE intent_id = ?', [$intent]))->toBe('completed');
    } finally {
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id IN (SELECT id FROM public.background_outbox WHERE reference_id IN (?, ?))', [$expired, $expiredWhileQueued]);
        $db->executeStatement('DELETE FROM public.background_outbox WHERE reference_id IN (?, ?, ?, ?)', [$expired, $abandoned, $expiredWhileQueued, $fresh]);
        $db->executeStatement('DELETE FROM public.notification_delivery WHERE cause = ?', [$cause]);
    }
});

it('does not send after a notification claim expires before SMTP begins', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $outbox = new Outbox($db);
    $delivery = new Delivery($db);
    $keys = new ProofKeys('', []);
    $queue = new NotificationQueue($db, $outbox, $keys);
    $notice = new Notification('fence-'.bin2hex(random_bytes(12)), 'notice@example.test', 'confirmed', 'en', 1, 'Confirmed', 'Body');
    $id = $db->transactional(static fn (): string => $queue->enqueue($notice));
    $intent = $db->fetchOne('SELECT id FROM public.background_outbox WHERE reference_id = ?', [$id]);

    try {
        $stale = $delivery->claim('notification', $intent, 'first', 60);
        $db->executeStatement("UPDATE public.background_delivery SET lease_expires_at = clock_timestamp() - INTERVAL '1 second' WHERE intent_id = ?", [$intent]);
        $owner = $delivery->claim('notification', $intent, 'second', 60);
        expect($owner)->toBeInstanceOf(DeliveryClaim::class);
        $transport = new class implements TransportInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new LogicException('A stale owner must not call SMTP.');
            }

            public function __toString(): string
            {
                return 'notification-probe';
            }
        };
        $sender = new NotificationSender($db, $delivery, $keys, $transport, new RequestStack(), 'sender@example.test');
        expect($sender->send(new BackgroundMessage($intent, 'notification.send', 1, $id), $stale))->toBeNull();
        expect($db->fetchOne('SELECT stage FROM public.notification_delivery WHERE id = ?', [$id]))->toBe('pending');
        expect($delivery->ownsClaim($owner))->toBeTrue();
    } finally {
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id = ?', [$intent]);
        $db->executeStatement('DELETE FROM public.background_outbox WHERE reference_id = ?', [$id]);
        $db->executeStatement('DELETE FROM public.notification_delivery WHERE id = ?', [$id]);
    }
});

it('refuses synchronous SMTP under a request session or an open business transaction', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect(class_exists(NotificationSender::class))->toBeTrue();
    $requests = new RequestStack();
    $sender = new NotificationSender($db, new Delivery($db), new ProofKeys('', []), Transport::fromDsn('smtp://unused.invalid:1025'), $requests, 'sender@example.test');
    $id = BackgroundProbe::REFERENCE;
    $message = new BackgroundMessage($id, 'notification.send', 1, $id);
    $claim = new DeliveryClaim('notification', $id, 'test-worker', 1, 1);
    $request = Request::create('/api/example');
    $session = new Session(new MockArraySessionStorage());
    $session->set('value', 1);
    $request->setSession($session);
    $requests->push($request);
    try {
        expect(fn () => $sender->send($message, $claim))->toThrow(LogicException::class);
    } finally {
        $requests->pop();
    }

    $db->beginTransaction();
    try {
        expect(fn () => $sender->send($message, $claim))->toThrow(LogicException::class);
    } finally {
        $db->rollBack();
    }
});
