<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class ContentProcess
{
    private mixed $process;
    private array $pipes = [];
    public readonly int $connectionId;

    public function __construct()
    {
        $this->process = proc_open(
            [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'opcache.revalidate_freq=0', '-d', 'memory_limit=512M', '/app/tests/Support/content-process.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
        );
        $ready = is_resource($this->process) ? $this->read() : [];
        if (($ready['ready'] ?? false) !== true || !is_int($ready['connection'] ?? null)) {
            throw new \RuntimeException('Content process initialization failed; diagnostics withheld');
        }
        $this->connectionId = $ready['connection'];
    }

    public function send(array $command): void
    {
        fwrite($this->pipes[0], json_encode($command, JSON_THROW_ON_ERROR) . "\n");
        fflush($this->pipes[0]);
    }

    public function read(int $seconds = 10): array
    {
        $read = [$this->pipes[1]];
        $write = $except = [];
        if (stream_select($read, $write, $except, $seconds) !== 1) {
            throw new \RuntimeException('Content process barrier timed out');
        }
        $line = fgets($this->pipes[1]);
        if ($line === false) {
            throw new \RuntimeException('Content process ended before barrier; diagnostics withheld');
        }

        return json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    }

    public function command(array $command): array
    {
        $this->send($command);
        if ($this->read() !== ['entered' => $command['action']]) {
            throw new \RuntimeException('Content process command barrier failed');
        }

        return $this->read();
    }

    public function waiting(): bool
    {
        $read = [$this->pipes[1]];
        $write = $except = [];

        return stream_select($read, $write, $except, 0, 100000) === 0;
    }

    public function awaitLockWait(): void
    {
        $deadline = microtime(true) + 3;
        do {
            $row = \Bitrix\Main\Application::getConnection()->query(
                "SELECT STATE FROM information_schema.PROCESSLIST WHERE ID={$this->connectionId}",
            )->fetch();
            if ($row && $row['STATE'] === 'User lock') {
                return;
            }
            if (!$this->waiting()) {
                throw new \RuntimeException('Content operation completed without waiting for the owner');
            }
        } while (microtime(true) < $deadline);
        throw new \RuntimeException('Content operation did not reach the database lock barrier');
    }

    public function close(): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        $this->send(['action' => 'exit']);
        fclose($this->pipes[0]);
        stream_get_contents($this->pipes[1]);
        $errors = stream_get_contents($this->pipes[2]);
        fclose($this->pipes[1]);
        fclose($this->pipes[2]);
        $exit = proc_close($this->process);
        $this->process = null;
        if ($exit !== 0 || $errors !== '') {
            throw new \RuntimeException('Content process failed; diagnostics withheld');
        }
    }
}
