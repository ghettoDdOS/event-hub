<?php

declare(strict_types=1);

use App\Module\Content\EventConditionsProvider;
use App\Module\Content\KnownConditions;
use App\Module\Content\SnapshotStore;
use App\Module\Content\SyncFailure;
use App\Module\Content\SyncLease;
use App\Tests\Support\ContentHandoffFixture;
use App\Tests\Support\ContentSnapshotFixture;
use App\Tests\Support\LiveSnapshotProbe;
use Doctrine\DBAL\Connection;

require dirname(__DIR__).'/bootstrap.php';
$kernel = new App\Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$db = $container->get(Connection::class);
$provider = $container->get(EventConditionsProvider::class);
$mode = $argv[1] ?? 'consumer';
$lease = null;
$exit = 0;

try {
    if ('live' === $mode) {
        $consumer = LiveSnapshotProbe::consumer($db, $container);
        $lease = SyncLease::acquire($db) ?? throw new SyncFailure('busy');
        // Network I/O finishes before locks contend; the original five-second deadline still applies.
        $snapshot = $consumer->load();
    }
    fwrite(STDOUT, json_encode(['pid' => (int) $db->fetchOne('SELECT pg_backend_pid()')], JSON_THROW_ON_ERROR)."\n");
    fflush(STDOUT);
    if (false === fgets(STDIN)) {
        throw new RuntimeException('Missing worker barrier signal.');
    }
    if ('live' === $mode) {
        $result = (new SnapshotStore($db))->apply($snapshot, $lease) ? 'applied' : 'unchanged';
        fwrite(STDOUT, $result."\n");
    } elseif ('sync' === $mode || str_starts_with($mode, 'fixture-')) {
        $result = match ($mode) {
            'sync' => ContentHandoffFixture::apply($db, changed: true),
            'fixture-price' => ContentHandoffFixture::apply($db, changes: ['priceMinor' => 29900]),
            'fixture-publication' => ContentHandoffFixture::apply($db, changes: ['status' => 'hidden']),
            'fixture-capacity' => ContentHandoffFixture::apply($db, changes: ['capacity' => 2]),
            default => throw new InvalidArgumentException('Unknown snapshot race fixture.'),
        };
        fwrite(STDOUT, $result."\n");
    } else {
        $result = $provider->withLocked(ContentSnapshotFixture::EVENT, static fn (KnownConditions $conditions): array => [
            'transaction' => $db->isTransactionActive(),
            'isolation' => $db->fetchOne('SHOW transaction_isolation'),
            'generation' => $conditions->generation,
            'priceMinor' => $conditions->priceMinor,
            'status' => $conditions->status,
            'capacity' => $conditions->capacity,
        ]);
        fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR)."\n");
    }
} catch (Throwable $error) {
    if ('live' !== $mode) {
        throw $error;
    }
    fwrite(STDERR, ($error instanceof SyncFailure ? $error->reason : 'live_snapshot_probe_failed')."\n");
    $exit = 1;
} finally {
    $lease?->release();
    $db->close();
    $kernel->shutdown();
}
exit($exit);
