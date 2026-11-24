<?php

declare(strict_types=1);

use App\Integration\Messaging\BackgroundAmqp;
use App\Kernel;
use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\Repository\Delivery;
use App\Module\Background\Repository\Outbox;
use App\Module\Background\Service\Consumer;
use App\Tests\Support\BackgroundProbe;
use Doctrine\DBAL\Connection;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$db = $kernel->getContainer()->get('doctrine.dbal.default_connection');
$delivery = new Delivery($db);
$consumer = new Consumer($db, $delivery, new Outbox($db), new BackgroundAmqp(BackgroundProbe::dsn()));
$consumer->run('jobs', 'process-probe', [
    'jobs.effect_probe:1' => static function (BackgroundMessage $message, DeliveryClaim $claim) use ($db, $delivery, $argv): null {
        if ('drain' === $argv[1]) {
            fwrite(STDOUT, "handling\n");
            usleep(1500000);
        }
        $db->transactional(static function (Connection $db) use ($delivery, $claim, $message): void {
            $completed = $delivery->complete($claim, static function () use ($db, $message): void {
                $db->executeStatement("INSERT INTO public.sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES (?, '', 1, 1)", [$message->intentId]);
            });
            if (!$completed) {
                throw new RuntimeException('The probe lost its delivery lease.');
            }
        });
        if ('crash' === $argv[1]) {
            fwrite(STDOUT, "effect committed\n");
            sleep(30);
        }

        return null;
    },
]);
