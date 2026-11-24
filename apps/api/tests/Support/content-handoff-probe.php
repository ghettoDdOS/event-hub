<?php

declare(strict_types=1);

use App\Module\Content\EventConditionsProvider;
use App\Module\Content\KnownConditions;
use App\Tests\Support\ContentHandoffFixture;
use App\Tests\Support\ContentSnapshotFixture;
use Doctrine\DBAL\Connection;

require dirname(__DIR__).'/bootstrap.php';
$kernel = new App\Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$db = $container->get(Connection::class);
$provider = $container->get(EventConditionsProvider::class);
fwrite(STDOUT, json_encode(['pid' => (int) $db->fetchOne('SELECT pg_backend_pid()')], JSON_THROW_ON_ERROR)."\n");
fflush(STDOUT);
fgets(STDIN);

try {
    if ('sync' === ($argv[1] ?? '')) {
        fwrite(STDOUT, ContentHandoffFixture::apply($db, changed: true)."\n");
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
} finally {
    $db->close();
    $kernel->shutdown();
}
