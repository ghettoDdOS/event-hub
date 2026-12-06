<?php

declare(strict_types=1);

use App\Integration\Cms\CurrentOrganizerAssignments;
use App\Integration\Messaging\BackgroundAmqp;
use App\Integration\Messaging\PublishOutcome;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\DTO\DeliveryState;
use App\Module\Background\DTO\OutboxClaim;
use App\Module\Background\Repository\Delivery;
use App\Module\Background\Repository\Outbox;
use App\Module\Booking\Service\ParticipantCsvExportAccess;
use App\Module\Booking\Service\ParticipantCsvExportRequest;
use App\Module\Booking\Service\ParticipantCsvExportWorker;
use App\Module\Booking\Service\ParticipantCsvSnapshot;
use App\Module\Booking\Service\ParticipantCsvStorage;
use App\Module\Content\EventConditionsProvider;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Operations\OperationsAudit;
use App\Tests\Support\BackgroundProbe;
use App\Tests\Support\ParticipantCsvFixture;
use App\Tests\Support\ParticipantCsvWorkerFixture;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    self::bootKernel();
    $this->db = self::getContainer()->get(Connection::class);
    $this->fixture = new ParticipantCsvWorkerFixture($this->db);
    $this->delivery = new Delivery($this->db);
    $this->assigned = [$this->fixture->actor];
    $this->cmsStatus = 200;
    $client = new MockHttpClient(fn () => new MockResponse(json_encode([
        'eventId' => ParticipantCsvFixture::EVENT, 'organizerIds' => $this->assigned, 'checkedAt' => '2026-12-04T12:00:00Z',
    ], JSON_THROW_ON_ERROR), ['http_code' => $this->cmsStatus, 'response_headers' => ['content-type: application/json']]));
    $this->assignments = new CurrentOrganizerAssignments($client, 'https://cms.example.test', str_repeat('a', 32), null, null, new NullLogger());
    $this->worker = static function (Connection $db, Delivery $delivery, CurrentOrganizerAssignments $assignments, string $directory): ParticipantCsvExportWorker {
        return new ParticipantCsvExportWorker($db, $delivery,
            new ParticipantCsvExportAccess($db, self::getContainer()->get(AccountAccess::class), $assignments),
            new ParticipantCsvSnapshot($db), new ParticipantCsvStorage($directory));
    };
});

it('finishes without a file when the organizer assignment was revoked before processing', function (): void {
    $this->assigned = [];
    $worker = ($this->worker)($this->db, $this->delivery, $this->assignments, $this->fixture->directory);
    $claim = $this->delivery->claim('jobs', $this->fixture->message->intentId, 'revoked-worker', 30);
    expect($worker->handle($this->fixture->message, $claim))->toBeNull()
        ->and($this->db->fetchOne('SELECT status FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]))->toBe('failed')
        ->and(glob($this->fixture->directory.'/*') ?: [])->toBeEmpty();
});

it('retries an unavailable CMS check on the same export and publishes after recovery', function (): void {
    $this->cmsStatus = 503;
    $worker = ($this->worker)($this->db, $this->delivery, $this->assignments, $this->fixture->directory);
    $claim = $this->delivery->claim('jobs', $this->fixture->message->intentId, 'unavailable-worker', 30);
    expect($worker->handle($this->fixture->message, $claim))->toBe(DeliveryError::Retryable)
        ->and($this->db->fetchOne('SELECT status FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]))->toBe('preparing')
        ->and(glob($this->fixture->directory.'/*') ?: [])->toBeEmpty();
    $this->db->transactional(fn () => $this->delivery->recordError($claim, DeliveryError::Retryable));
    $this->db->executeStatement("UPDATE background_delivery SET next_attempt_at = clock_timestamp() - INTERVAL '1 second' WHERE intent_id = ?", [$claim->intentId]);
    $this->cmsStatus = 200;
    $retry = $this->delivery->claim('jobs', $claim->intentId, 'recovered-worker', 30);
    expect($worker->handle($this->fixture->message, $retry))->toBeNull()
        ->and($this->db->fetchOne('SELECT status FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]))->toBe('ready')
        ->and(glob($this->fixture->directory.'/*.csv'))->toHaveCount(1);
});

it('retries a storage outage without exposing a partial or failing the export immediately', function (): void {
    mkdir($this->fixture->directory, 0700, true);
    touch($this->fixture->directory.'/blocked');
    $worker = ($this->worker)($this->db, $this->delivery, $this->assignments, $this->fixture->directory.'/blocked');
    $claim = $this->delivery->claim('jobs', $this->fixture->message->intentId, 'storage-worker', 30);
    expect($worker->handle($this->fixture->message, $claim))->toBe(DeliveryError::Retryable)
        ->and($this->db->fetchOne('SELECT status FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]))->toBe('preparing');
});

it('explains a row limit failure without publishing a CSV', function (): void {
    ParticipantCsvFixture::seed($this->db, 15001, $this->fixture->actor);
    $worker = ($this->worker)($this->db, $this->delivery, $this->assignments, $this->fixture->directory);
    $claim = $this->delivery->claim('jobs', $this->fixture->message->intentId, 'oversized-worker', 30);
    expect($worker->handle($this->fixture->message, $claim))->toBeNull();
    $row = $this->db->fetchAssociative('SELECT * FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]);
    expect($row['status'])->toBe('failed')
        ->and($row['failure_code'] ?? null)->toBe('EXPORT_TOO_LARGE')
        ->and(glob($this->fixture->directory.'/*') ?: [])->toBeEmpty();
});

it('does not leave an export preparing when the final CMS attempt fails', function (): void {
    $this->cmsStatus = 503;
    $worker = ($this->worker)($this->db, $this->delivery, $this->assignments, $this->fixture->directory);
    $claim = $this->delivery->claim('jobs', $this->fixture->message->intentId, 'abandoned-cms-worker', 30);
    $this->db->executeStatement("UPDATE background_delivery SET attempts = 5, lease_expires_at = clock_timestamp() - INTERVAL '1 second' WHERE intent_id = ?", [$claim->intentId]);
    $last = $this->delivery->claim('jobs', $claim->intentId, 'final-cms-worker', 30);
    expect($last->attempt)->toBe(6)
        ->and($worker->handle($this->fixture->message, $last))->toBe(DeliveryError::Retryable)
        ->and($this->db->transactional(fn () => $this->delivery->recordError($last, DeliveryError::Retryable)))->toBe(DeliveryState::Failed);
    $this->cmsStatus = 200;
    $accounts = self::getContainer()->get(AccountAccess::class);
    $requests = new ParticipantCsvExportRequest($this->db, self::getContainer()->get(EventConditionsProvider::class),
        new ParticipantCsvExportAccess($this->db, $accounts, $this->assignments),
        new Outbox($this->db), new OperationsAudit($this->db), new NativeClock());
    $state = $requests->state($accounts->current($this->fixture->actor, 1), ParticipantCsvFixture::EVENT, $this->fixture->message->referenceId);
    expect($state['status'])->toBe('failed')->and($state['failureCode'] ?? null)->toBe('EXPORT_PROCESSING_FAILED');
});

afterEach(function (): void {
    $this->fixture->clean();
    self::ensureKernelShutdown();
});

it('publishes a complete private CSV and commits ready state with its delivery', function (): void {
    expect(class_exists(ParticipantCsvExportWorker::class))->toBeTrue();
    $storage = new ParticipantCsvStorage($this->fixture->directory);
    $access = new ParticipantCsvExportAccess($this->db, self::getContainer()->get(AccountAccess::class), $this->assignments);
    $worker = new ParticipantCsvExportWorker($this->db, $this->delivery, $access, new ParticipantCsvSnapshot($this->db), $storage);
    $claim = $this->delivery->claim('jobs', $this->fixture->message->intentId, 'csv-worker', 30);
    expect($claim)->toBeInstanceOf(DeliveryClaim::class);

    expect($worker->handle($this->fixture->message, $claim))->toBeNull();
    $row = $this->db->fetchAssociative('SELECT * FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]);
    $files = glob($this->fixture->directory.'/*');
    expect($row['status'])->toBe('ready')
        ->and($this->db->fetchOne('SELECT stage FROM background_delivery WHERE intent_id = ?', [$claim->intentId]))->toBe('completed')
        ->and($files)->toHaveCount(1)
        ->and(basename($files[0]))->toBe($row['artifact_key'])
        ->and(file_get_contents($files[0]))->toBe("\xEF\xBB\xBFe-mail,имя,\"дата записи\",\"статус записи\"\r\n")
        ->and(fileperms($files[0]) & 0777)->toBe(0600)
        ->and(fileperms($this->fixture->directory) & 0777)->toBe(0700)
        ->and((new DateTimeImmutable($row['expires_at']))->getTimestamp() - (new DateTimeImmutable($row['ready_at']))->getTimestamp())->toBe(86400);
});

it('keeps a ready artifact and its original deadline unchanged on a duplicate delivery', function (): void {
    $worker = ($this->worker)($this->db, $this->delivery, $this->assignments, $this->fixture->directory);
    $claim = $this->delivery->claim('jobs', $this->fixture->message->intentId, 'first-worker', 30);
    expect($worker->handle($this->fixture->message, $claim))->toBeNull();
    $original = $this->db->fetchAssociative('SELECT artifact_key, ready_at, expires_at FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]);
    $this->db->executeStatement("UPDATE background_delivery SET stage = 'pending' WHERE intent_id = ?", [$claim->intentId]);
    $this->assigned = [];
    $duplicate = $this->delivery->claim('jobs', $claim->intentId, 'duplicate-worker', 30);
    expect($worker->handle($this->fixture->message, $duplicate))->toBeNull()
        ->and($this->db->fetchAssociative('SELECT artifact_key, ready_at, expires_at FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]))->toBe($original)
        ->and(glob($this->fixture->directory.'/*.csv'))->toHaveCount(1);
});

it('does not publish from an expired claim reclaimed by another worker', function (): void {
    $worker = ($this->worker)($this->db, $this->delivery, $this->assignments, $this->fixture->directory);
    $stale = $this->delivery->claim('jobs', $this->fixture->message->intentId, 'abandoned-worker', 30);
    $this->db->executeStatement("UPDATE background_delivery SET lease_expires_at = clock_timestamp() - INTERVAL '1 second' WHERE intent_id = ?", [$stale->intentId]);
    $current = $this->delivery->claim('jobs', $stale->intentId, 'replacement-worker', 30);
    expect($worker->handle($this->fixture->message, $stale))->toBeNull()
        ->and(glob($this->fixture->directory.'/*') ?: [])->toBeEmpty()
        ->and($worker->handle($this->fixture->message, $current))->toBeNull()
        ->and(glob($this->fixture->directory.'/*.csv'))->toHaveCount(1);
});

it('recovers through the real jobs console after a killed worker wrote an uncommitted artifact', function (): void {
    $this->db->executeStatement("UPDATE identity_account_role SET role = 'admin' WHERE account_id = ?", [$this->fixture->actor]);
    $amqp = new BackgroundAmqp(BackgroundProbe::dsn());
    $amqp->setup();
    $queue = BackgroundProbe::queue('eventhub.background.jobs');
    $queue->purge();
    $message = $this->fixture->message;
    $publication = new OutboxClaim($message->intentId, $message->type, 1, $message->referenceId, 'csv-cli', 1);
    $console = fn (): Process => new Process(
        [PHP_BINARY, 'bin/console', 'app:booking:consume-reschedules', '--once', '--env=test', '--no-interaction'],
        dirname(__DIR__, 2), ['PARTICIPANT_CSV_DIRECTORY' => $this->fixture->directory, 'NOTIFICATION_PROOF_KEYS' => '{}'], timeout: 10,
    );
    $worker = $console();
    $this->db->executeStatement(<<<'SQL'
        CREATE FUNCTION csv_worker_pause() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF NEW.status = 'ready' THEN PERFORM pg_sleep(15); END IF;
            RETURN NEW;
        END $$
        SQL);
    $this->db->executeStatement('CREATE TRIGGER csv_worker_pause BEFORE UPDATE ON participant_csv_export FOR EACH ROW EXECUTE FUNCTION csv_worker_pause()');
    try {
        expect($amqp->publish($publication))->toBe(PublishOutcome::Confirmed);
        $worker->start();
        $deadline = microtime(true) + 5;
        do {
            $files = glob($this->fixture->directory.'/*.csv') ?: [];
            if ([] !== $files || !$worker->isRunning()) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect($worker->isRunning())->toBeTrue($worker->getOutput().$worker->getErrorOutput());
        expect($files)->toHaveCount(1);
        $worker->stop(0, SIGKILL);
        expect($this->db->fetchOne('SELECT status FROM participant_csv_export WHERE id = ?', [$message->referenceId]))->toBe('preparing');
        $this->db->executeStatement('DROP TRIGGER csv_worker_pause ON participant_csv_export');
        $this->db->executeStatement("UPDATE background_delivery SET lease_expires_at = clock_timestamp() - INTERVAL '1 second' WHERE intent_id = ?", [$message->intentId]);
        $replacement = $console();
        expect($replacement->run())->toBe(0, $replacement->getErrorOutput());
        $ready = $this->db->fetchAssociative('SELECT status, artifact_key, expires_at FROM participant_csv_export WHERE id = ?', [$message->referenceId]);
        expect($ready['status'])->toBe('ready')
            ->and(file_get_contents($this->fixture->directory.'/'.$ready['artifact_key']))->toStartWith("\xEF\xBB\xBF")
            ->and($queue->get(AMQP_AUTOACK))->toBeNull();
        expect($amqp->publish($publication))->toBe(PublishOutcome::Confirmed);
        expect($console()->run())->toBe(0)
            ->and($this->db->fetchAssociative('SELECT status, artifact_key, expires_at FROM participant_csv_export WHERE id = ?', [$message->referenceId]))->toBe($ready)
            ->and(glob($this->fixture->directory.'/*.csv'))->toHaveCount(2)
            ->and(glob($this->fixture->directory.'/*.part'))->toBeEmpty();
    } finally {
        $worker->stop(0, SIGKILL);
        $this->db->executeStatement('DROP TRIGGER IF EXISTS csv_worker_pause ON participant_csv_export');
        $this->db->executeStatement('DROP FUNCTION csv_worker_pause()');
        $queue->purge();
    }
});
