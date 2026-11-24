<?php

declare(strict_types=1);

use App\Module\Content\ContentSynchronizer;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Module\Content\SyncDiagnostics;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\Process;

it('reports last success and a safe failure reason without upstream tokens or bodies', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement('DELETE FROM content_document');
    $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL,last_success_at=NULL WHERE id=1');
    try {
        $schema = new SnapshotSchema('https://cms.example.test');
        $valid = new SnapshotConsumer(Fixture::client(Fixture::snapshot()), $schema, 'service-read-key');
        expect((new ContentSynchronizer($db, $valid, new SnapshotStore($db)))->once())->toBe('applied');
        $secret = 'upstream-private-body-token';
        $http = new MockHttpClient(new MockResponse($secret, ['http_code' => 503]), 'https://cms.example.test');
        $failed = new SnapshotConsumer($http, $schema, 'secret-bearer-key');
        expect((new ContentSynchronizer($db, $failed, new SnapshotStore($db)))->once())->toBe('upstream_unavailable');
        $status = (new SyncDiagnostics($db))->status();
        expect($status['generation'])->toBe(1)->and($status['result'])->toBe('upstream_unavailable')
            ->and($status['lastSuccessAt'])->not->toBeNull()->and($status['ageSeconds'])->toBeGreaterThanOrEqual(0);
        $app = new Application(self::$kernel);
        $tester = new CommandTester($app->find('app:content:status'));
        expect($tester->execute([]))->toBe(0);
        $output = $tester->getDisplay();
        expect($output)->toContain('upstream_unavailable')->not->toContain($secret, 'secret-bearer-key', 'DATABASE_URL');
        $source = Fixture::snapshot([], ['schemaVersion' => 'unsupported']);
        $invalid = new SnapshotConsumer(Fixture::client($source), $schema, 'service-read-key');
        expect((new ContentSynchronizer($db, $invalid, new SnapshotStore($db)))->once())->toBe('invalid_snapshot')
            ->and((new SyncDiagnostics($db))->status()['lastSuccessAt'])->toBe($status['lastSuccessAt']);
    } finally {
        $db->executeStatement('DELETE FROM content_document');
        $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL,last_success_at=NULL WHERE id=1');
    }
});

it('stops the polling worker cleanly on SIGTERM without abandoning a SQL transaction', function (): void {
    $worker = new Process([PHP_BINARY, 'bin/console', 'app:content:sync', '--loop', '--time-limit=15'], dirname(__DIR__, 2),
        ['APP_ENV' => 'test', 'APP_RUNTIME_OPTIONS' => '{"dotenv_path":".env.example"}']);
    $worker->setTimeout(20);
    try {
        $worker->start();
        expect($worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, '"result"')))->toBeTrue();
        $start = microtime(true);
        $worker->signal(SIGTERM);
        $worker->wait();
        expect($worker->getExitCode())->toBe(0)->and(microtime(true) - $start)->toBeLessThan(3);
    } finally {
        $worker->stop();
    }
});

it('returns safe storage diagnostics without publishing the connection error', function (): void {
    $process = new Process([PHP_BINARY, 'bin/console', 'app:content:status', '--env=test'], dirname(__DIR__, 2), [
        'TEST_DATABASE_URL' => 'postgresql://diagnostic-user:private-diagnostic-password@127.0.0.1:1/eventhub_test?serverVersion=17',
    ]);
    $process->setTimeout(10);
    $process->run();
    expect($process->getExitCode())->toBe(1)
        ->and(trim($process->getOutput()))->toBe('{"result":"storage_unavailable"}')
        ->and($process->getOutput().$process->getErrorOutput())->not->toContain('private-diagnostic-password', 'diagnostic-user', 'SQLSTATE');
});
