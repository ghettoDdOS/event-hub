<?php

declare(strict_types=1);

use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\DTO\CancellationRequest;
use App\Module\Booking\Service\CancelBooking;
use App\Module\Booking\Service\CreateBooking;
use App\Module\Identity\Service\AccountAccess;
use Doctrine\DBAL\Connection;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new App\Kernel('test', true);
$kernel->boot();
$services = $kernel->getContainer()->get('test.service_container');
$db = $services->get(Connection::class);
$accounts = new AccountAccess($db, new NativePasswordHasher());
$owner = $accounts->current($argv[1], 1) ?? throw new RuntimeException('Missing test owner.');
$mode = $argv[3];
$body = 'barrier' === $mode ? null : json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
fwrite(STDOUT, $db->fetchOne('SELECT pg_backend_pid()')."\n");
fflush(STDOUT);
if ('barrier' === $mode) {
    $payload = fgets(STDIN);
    if (false === $payload) {
        exit(1);
    }
    $body = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
}
try {
    $acceptance = 'cancel' === $mode
        ? $services->get(CancelBooking::class)->cancel($owner, CancellationRequest::fromInput($argv[4], $body), $argv[2], $argv[5] ?? null)
        : $services->get(CreateBooking::class)->place($owner, $body, $argv[2]);
} catch (BookingRejected $rejection) {
    fwrite(STDOUT, json_encode(['code' => $rejection->getMessage()], JSON_THROW_ON_ERROR)."\n");
    exit(0);
}
if ('lose-response' === $mode) {
    fwrite(STDOUT, "committed\n");
    exit(17);
}
fwrite(STDOUT, json_encode($acceptance, JSON_THROW_ON_ERROR)."\n");
