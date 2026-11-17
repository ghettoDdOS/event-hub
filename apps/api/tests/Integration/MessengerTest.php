<?php

declare(strict_types=1);

use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\Process;

it('delivers a technical message through RabbitMQ to a real worker', function (): void {
    self::bootKernel();
    $marker = bin2hex(random_bytes(12));
    self::getContainer()->get(MessageBusInterface::class)->dispatch(new App\Integration\Messaging\TechnicalProbe($marker));
    $process = new Process([PHP_BINARY, 'bin/console', 'messenger:consume', 'technical', '--limit=1', '--time-limit=10', '--no-interaction'], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_RUNTIME_OPTIONS' => '{"dotenv_path":".env.example"}']);
    $process->setTimeout(20);
    $process->run();

    expect($process->getExitCode())->toBe(0);
    expect($process->getErrorOutput())->toContain('technical_probe_handled', $marker);
});

it('stops the idle worker cleanly on SIGTERM', function (): void {
    $process = new Process([PHP_BINARY, 'bin/console', 'messenger:consume', 'technical', '--time-limit=15', '--no-interaction', '-vv'], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_RUNTIME_OPTIONS' => '{"dotenv_path":".env.example"}']);
    $process->setTimeout(20);
    $process->start();
    try {
        expect($process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'Consuming messages')))->toBeTrue();
        usleep(250000);
        $start = microtime(true);
        $process->signal(SIGTERM);
        $process->wait();
        expect($process->getExitCode())->toBe(0);
        expect(microtime(true) - $start)->toBeLessThan(5);
    } finally {
        $process->stop();
    }
});
