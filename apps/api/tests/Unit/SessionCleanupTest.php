<?php

declare(strict_types=1);

use App\Shared\Session\CleanupSessionsCommand;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

it('rejects an unsafe cleanup batch before connecting to a database', function (int $batch): void {
    $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => 'unreachable.invalid', 'dbname' => 'unused']);
    $tester = new CommandTester(new CleanupSessionsCommand($connection, $batch));

    expect($tester->execute([]))->toBe(Command::INVALID);
    expect($connection->isConnected())->toBeFalse();
})->with([0, -1, 10001]);
