<?php

declare(strict_types=1);

use App\Integration\Cms\CurrentOrganizerAssignments;
use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\Service\ParticipantCsvExportAccess;
use App\Module\Booking\Service\ParticipantCsvExportCleanup;
use App\Module\Booking\Service\ParticipantCsvExportDownload;
use App\Module\Booking\Service\ParticipantCsvStorage;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Operations\OperationsAudit;
use App\Tests\Support\ParticipantCsvFixture;
use App\Tests\Support\ParticipantCsvWorkerFixture;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    self::bootKernel();
    $this->db = self::getContainer()->get(Connection::class);
    $this->fixture = new ParticipantCsvWorkerFixture($this->db);
    $this->clock = new MockClock('2035-12-04T12:00:00Z');
    $this->storage = new ParticipantCsvStorage($this->fixture->directory);
    $this->key = $this->storage->publish("private-participant@example.test,Private participant\r\n");
    $this->db->executeStatement(<<<'SQL'
        UPDATE participant_csv_export SET status = 'ready', artifact_key = ?,
            ready_at = '2035-12-03T12:00:00Z', expires_at = '2035-12-04T12:00:00Z' WHERE id = ?
        SQL, [$this->key, $this->fixture->message->referenceId]);
    $this->assigned = [$this->fixture->actor];
    $this->cmsStatus = 200;
    $this->accounts = self::getContainer()->get(AccountAccess::class);
    $this->actor = $this->accounts->current($this->fixture->actor, 1);
    $client = new MockHttpClient(fn () => new MockResponse(json_encode([
        'eventId' => ParticipantCsvFixture::EVENT, 'organizerIds' => $this->assigned, 'checkedAt' => '2035-12-04T12:00:00Z',
    ], JSON_THROW_ON_ERROR), ['http_code' => $this->cmsStatus, 'response_headers' => ['content-type: application/json']]));
    $this->access = new ParticipantCsvExportAccess($this->db, $this->accounts,
        new CurrentOrganizerAssignments($client, 'https://cms.example.test', str_repeat('a', 32), null, null, new NullLogger()));
});

afterEach(function (): void {
    $this->fixture->clean();
    self::ensureKernelShutdown();
});

it('allows the last instant before expiry but refuses the exact 24 hour boundary before cleanup', function (): void {
    expect(class_exists(ParticipantCsvExportDownload::class))->toBeTrue();
    $download = new ParticipantCsvExportDownload($this->db, $this->access, $this->storage, new OperationsAudit($this->db), $this->clock);
    $this->clock->modify('-1 microsecond');
    $stream = $download->open($this->actor, ParticipantCsvFixture::EVENT, $this->fixture->message->referenceId, 'download-before-expiry');
    try {
        expect(stream_get_contents($stream))->toBe("private-participant@example.test,Private participant\r\n");
    } finally {
        fclose($stream);
    }
    $this->clock->modify('+1 microsecond');
    expect(fn () => $download->open($this->actor, ParticipantCsvFixture::EVENT, $this->fixture->message->referenceId, 'download-at-expiry'))
        ->toThrow(BookingRejected::class, 'EXPORT_EXPIRED');
    expect(is_file($this->fixture->directory.'/'.$this->key))->toBeTrue()
        ->and($this->db->fetchAllAssociative('SELECT target_id, subject, result FROM operations_audit WHERE actor_account_id = ?', [$this->actor->id]))
        ->toBe([['target_id' => ParticipantCsvFixture::EVENT, 'subject' => 'status:all', 'result' => 'allowed']]);
});

it('rechecks the current organizer access before every download and lets the owner admin bypass CMS', function (): void {
    expect(class_exists(ParticipantCsvExportDownload::class))->toBeTrue();
    $download = new ParticipantCsvExportDownload($this->db, $this->access, $this->storage, new OperationsAudit($this->db), $this->clock);
    $this->clock->modify('-1 hour');
    $this->assigned = [];
    expect(fn () => $download->open($this->actor, ParticipantCsvFixture::EVENT, $this->fixture->message->referenceId, 'revoked-download'))
        ->toThrow(BookingRejected::class, 'ORGANIZATIONAL_ACCESS_REQUIRED');
    $this->cmsStatus = 503;
    expect(fn () => $download->open($this->actor, ParticipantCsvFixture::EVENT, $this->fixture->message->referenceId, 'unavailable-download'))
        ->toThrow(BookingRejected::class, 'CMS_ASSIGNMENT_UNAVAILABLE');
    expect($this->db->fetchOne('SELECT count(*) FROM operations_audit WHERE actor_account_id = ?', [$this->actor->id]))->toBe(0);
    $this->db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'admin')", [$this->actor->id]);
    $stream = $download->open($this->actor, ParticipantCsvFixture::EVENT, $this->fixture->message->referenceId, 'admin-download');
    fclose($stream);
    $other = new ParticipantCsvWorkerFixture($this->db, 'admin');
    try {
        $principal = $this->accounts->current($other->actor, 1);
        expect(fn () => $download->open($principal, ParticipantCsvFixture::EVENT, $this->fixture->message->referenceId, 'other-owner'))
            ->toThrow(BookingRejected::class, 'EXPORT_NOT_FOUND');
        expect(fn () => $download->open($this->actor, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $this->fixture->message->referenceId, 'other-event'))
            ->toThrow(BookingRejected::class, 'EXPORT_NOT_FOUND');
    } finally {
        $other->clean();
    }
});

it('cleans expired files and old orphaned partials repeatedly without deleting a live ready artifact', function (): void {
    expect(class_exists(ParticipantCsvExportCleanup::class))->toBeTrue();
    $orphan = $this->storage->publish('orphan-private@example.test');
    $partial = $this->fixture->directory.'/'.str_repeat('a', 32).'.csv.part';
    touch($partial, $this->clock->now()->getTimestamp() - 86401);
    touch($this->fixture->directory.'/'.$orphan, $this->clock->now()->getTimestamp() - 86401);
    touch($this->fixture->directory.'/'.$this->key, $this->clock->now()->getTimestamp() - 86401);
    $cleanup = new ParticipantCsvExportCleanup($this->db, $this->storage, $this->clock);
    $this->clock->modify('-1 microsecond');
    $cleanup->run();
    expect(is_file($this->fixture->directory.'/'.$this->key))->toBeTrue()
        ->and(is_file($this->fixture->directory.'/'.$orphan))->toBeFalse()
        ->and(is_file($partial))->toBeFalse();
    $this->clock->modify('+1 microsecond');
    $cleanup->run();
    $cleanup->run();
    expect(glob($this->fixture->directory.'/*'))->toBeEmpty()
        ->and($this->db->fetchAssociative('SELECT status, artifact_key FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]))
        ->toBe(['status' => 'expired', 'artifact_key' => null]);
});

it('retains the artifact reference through a storage outage and retries cleanup after recovery', function (): void {
    expect(class_exists(ParticipantCsvExportCleanup::class))->toBeTrue();
    $cleanup = new ParticipantCsvExportCleanup($this->db, $this->storage, $this->clock);
    $offline = $this->fixture->directory.'-offline';
    rename($this->fixture->directory, $offline);
    try {
        expect(fn () => $cleanup->run())->toThrow(RuntimeException::class, 'participant_csv_storage_unavailable')
            ->and($this->db->fetchOne('SELECT artifact_key FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]))->toBe($this->key);
    } finally {
        rename($offline, $this->fixture->directory);
    }
    $cleanup->run();
    expect(is_file($this->fixture->directory.'/'.$this->key))->toBeFalse()
        ->and($this->db->fetchOne('SELECT artifact_key FROM participant_csv_export WHERE id = ?', [$this->fixture->message->referenceId]))->toBeNull();
});

it('runs automatic cleanup through the real console and stops the polling loop without printing participant data', function (): void {
    $this->db->executeStatement(<<<'SQL'
        UPDATE participant_csv_export SET created_at = statement_timestamp() - INTERVAL '2 days',
            ready_at = statement_timestamp() - INTERVAL '25 hours', expires_at = statement_timestamp() - INTERVAL '1 hour' WHERE id = ?
        SQL, [$this->fixture->message->referenceId]);
    $command = fn (array $options = []): Process => new Process(
        [PHP_BINARY, 'bin/console', 'app:booking:cleanup-participant-csv', ...$options, '--env=test', '--no-interaction'],
        dirname(__DIR__, 2), ['PARTICIPANT_CSV_DIRECTORY' => $this->fixture->directory], timeout: 10,
    );
    $once = $command();
    expect($once->run())->toBe(0, $once->getErrorOutput())
        ->and(is_file($this->fixture->directory.'/'.$this->key))->toBeFalse()
        ->and($once->getOutput().$once->getErrorOutput())->not->toContain('private-participant@example.test', 'Private participant', $this->key);
    $loop = $command(['--loop']);
    try {
        $loop->start();
        $deadline = microtime(true) + 5;
        do {
            if (str_contains($loop->getOutput(), 'Cleaned') || !$loop->isRunning()) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect($loop->isRunning())->toBeTrue($loop->getErrorOutput());
        $loop->signal(SIGTERM);
        expect($loop->wait())->toBe(0)
            ->and($loop->getOutput().$loop->getErrorOutput())->not->toContain('private-participant@example.test', 'Private participant', $this->key);
    } finally {
        $loop->stop(0);
    }
});
