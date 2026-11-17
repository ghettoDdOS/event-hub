<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Process\Process;

final class LocalHttpServer
{
    public readonly string $origin;
    private Process $process;

    public function __construct(string $router)
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if (false === $socket) {
            throw new \RuntimeException('Cannot reserve an isolated HTTP port.');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        if (false === $address) {
            throw new \RuntimeException('Cannot determine HTTP port.');
        }
        $this->origin = 'http://'.$address;
        $this->process = new Process([PHP_BINARY, '-S', $address, $router], dirname(__DIR__, 2), [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '1',
            'APP_RUNTIME_OPTIONS' => '{"dotenv_path":".env.example"}',
        ]);
        $this->process->setTimeout(20);
        $this->process->start();
        if (!$this->process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'Development Server'))) {
            throw new \RuntimeException('Isolated HTTP server did not start.');
        }
    }

    public function stop(): void
    {
        $this->process->stop();
    }
}
