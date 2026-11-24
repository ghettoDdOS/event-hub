<?php

declare(strict_types=1);

use App\Integration\Messaging\BackgroundAmqp;
use App\Integration\Messaging\PublishOutcome;
use App\Kernel;
use App\Module\Background\DTO\OutboxClaim;
use App\Module\Background\Repository\Outbox;
use App\Tests\Support\BackgroundProbe;
use Doctrine\DBAL\Connection;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$db = $kernel->getContainer()->get('doctrine.dbal.default_connection');
$outbox = new Outbox($db);

if ('commit' === $argv[1]) {
    $db->transactional(static function (Connection $db) use ($argv, $outbox): void {
        $db->executeStatement("INSERT INTO public.sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES (?, '', 1, 1)", [$argv[2]]);
        $outbox->append($argv[2], 'probe.accepted', 1, 'c2e09291-3906-41d9-aeef-817353074a80');
    });
    fwrite(STDOUT, "committed\n");
    sleep(30);
} elseif ('claim' === $argv[1]) {
    echo json_encode(array_map(static fn (OutboxClaim $claim): string => $claim->id, $outbox->claim($argv[2], 1, 30)), JSON_THROW_ON_ERROR);
} elseif ('publish' === $argv[1]) {
    $outcome = (new BackgroundAmqp(BackgroundProbe::dsn()))->publish(
        new OutboxClaim($argv[2], 'refund.create', 1, BackgroundProbe::REFERENCE, 'relay-crash', 1),
    );
    if (PublishOutcome::Confirmed !== $outcome) {
        throw new RuntimeException('The crash probe was not confirmed.');
    }
    fwrite(STDOUT, "published\n");
    sleep(30);
} else {
    throw new InvalidArgumentException('Unknown outbox probe action.');
}
