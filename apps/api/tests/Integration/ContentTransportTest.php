<?php

declare(strict_types=1);

use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SyncFailure;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;

it('verifies TLS and bounded decoded bytes using real HTTPS transport', function (): void {
    $directory = sys_get_temp_dir().'/eh-content-tls-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $options = ['config' => dirname(__DIR__).'/Fixtures/content-tls.cnf', 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
    $key = openssl_pkey_new($options);
    $request = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
    $certificate = openssl_csr_sign($request, null, $key, 1, $options);
    openssl_pkey_export($key, $private, options: $options);
    openssl_x509_export($certificate, $public);
    file_put_contents($directory.'/key.pem', $private);
    chmod($directory.'/key.pem', 0600);
    file_put_contents($directory.'/cert.pem', $public);
    $source = Fixture::snapshot();
    $state = static fn (string $mode) => file_put_contents($directory.'/state.json', json_encode(['source' => $source, 'mode' => $mode], JSON_THROW_ON_ERROR));
    $state('gzip');
    $server = new Process([PHP_BINARY, 'tests/Support/content-tls-server.php', $directory], dirname(__DIR__, 2));
    $worker = null;
    $server->setTimeout(20);
    try {
        $server->start();
        expect($server->waitUntil(static fn (string $type, string $output): bool => str_contains($output, '"port"')))->toBeTrue();
        $ready = json_decode(trim($server->getOutput()), true, 8, JSON_THROW_ON_ERROR);
        $origin = 'https://127.0.0.1:'.$ready['port'];
        $client = HttpClient::create(['cafile' => $directory.'/cert.pem']);
        $consumer = new SnapshotConsumer($client, new SnapshotSchema('https://cms.example.test'), 'fixture-read-key', origin: $origin);
        expect(iterator_to_array($consumer->load()->documents()))->toBe(Fixture::items());
        $observed = array_map(static fn (string $line) => json_decode($line, true, 8, JSON_THROW_ON_ERROR),
            file($directory.'/observed.jsonl', FILE_IGNORE_NEW_LINES));
        expect(array_column($observed, 'valid'))->toBe([true, true, true]);
        $untrusted = new SnapshotConsumer(HttpClient::create(), new SnapshotSchema('https://cms.example.test'), 'fixture-read-key', origin: $origin);
        expect(fn () => $untrusted->load())->toThrow(SyncFailure::class, 'upstream_unavailable');
        $state('redirect');
        expect(fn () => $consumer->load())->toThrow(SyncFailure::class, 'upstream_unavailable');
        $state('oversized');
        expect(fn () => $consumer->load())->toThrow(SyncFailure::class, 'budget_exceeded');
        $state('gzip');
        $bounded = new SnapshotConsumer($client, new SnapshotSchema('https://cms.example.test'), 'fixture-read-key', maxBytes: 128, origin: $origin);
        expect(fn () => $bounded->load())->toThrow(SyncFailure::class, 'budget_exceeded');
        $state('slow');
        $timed = new SnapshotConsumer($client, new SnapshotSchema('https://cms.example.test'), 'fixture-read-key', seconds: 0.1, origin: $origin);
        $started = microtime(true);
        expect(fn () => $timed->load())->toThrow(SyncFailure::class)
            ->and(microtime(true) - $started)->toBeLessThan(1);
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $db->executeStatement('DELETE FROM content_document');
        $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL WHERE id=1');
        $state('unavailable');
        $worker = new Process([PHP_BINARY, '-d', 'openssl.cafile='.$directory.'/cert.pem', '-d', 'curl.cainfo='.$directory.'/cert.pem',
            'bin/console', 'app:content:sync', '--loop', '--time-limit=25'], dirname(__DIR__, 2), [
                'APP_ENV' => 'test', 'CMS_API_URL' => $origin, 'CMS_READ_KEY' => 'fixture-read-key',
                'CMS_MEDIA_ORIGIN' => 'https://cms.example.test',
            ]);
        $worker->setTimeout(30);
        $worker->start();
        expect($worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'upstream_unavailable')))->toBeTrue();
        $state('gzip');
        $recovery = microtime(true);
        expect($worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, '"applied"')))->toBeTrue();
        expect(microtime(true) - $recovery)->toBeGreaterThan(8)->toBeLessThan(12)
            ->and((new App\Module\Content\EventConditionsProvider($db))->known(Fixture::EVENT)->generation)->toBe(1);
        $worker->signal(SIGTERM);
        $worker->wait();
        expect($worker->getExitCode())->toBe(0);
    } finally {
        $worker?->stop();
        if (isset($db)) {
            $db->executeStatement('DELETE FROM content_document');
            $db->executeStatement('UPDATE content_sync_state SET generation=0,checksum=NULL,source_created_at=NULL,last_success_at=NULL WHERE id=1');
        }
        $server->stop();
        foreach (['key.pem', 'cert.pem', 'state.json', 'observed.jsonl'] as $file) {
            if (is_file($directory.'/'.$file)) {
                unlink($directory.'/'.$file);
            }
        }
        rmdir($directory);
    }
});
