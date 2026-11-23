<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class ServiceHttp
{
    private mixed $process;
    private array $pipes = [];
    private readonly string $origin;

    /** @param array<string, string> $environment */
    public function __construct(array $environment, bool $native = false)
    {
        if ($native) {
            $this->origin = 'http://cms-web:8080';
            $this->process = null;
            return;
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
        if ($socket === false) {
            throw new \RuntimeException('Service HTTP fixture could not reserve a loopback listener');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->origin = 'http://' . $address;
        $this->process = proc_open(
            [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'opcache.revalidate_freq=0', '-d', 'memory_limit=512M', '-S', $address, '/app/public/content.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
            env_vars: array_replace(getenv(), $environment),
        );
        if (is_resource($this->process)) {
            $read = [$this->pipes[2]];
            $write = $except = [];
            if (stream_select($read, $write, $except, 3) === 1
                && str_contains((string) fgets($this->pipes[2]), 'Development Server')) {
                return;
            }
        }
        $this->close();
        throw new \RuntimeException('Service HTTP fixture did not become ready; diagnostics withheld');
    }

    /** @param array<string, string> $headers
     *  @return array{status: int, body: string, headers: list<string>}
     */
    public function request(string $path, string $method = 'GET', string $body = '', array $headers = []): array
    {
        if (class_exists(\EventHub\Content\ContentLock::class)) {
            \EventHub\Content\ContentLock::finish();
        }
        $lines = ['Host: ' . getenv('CMS_HOST')];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body,
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
        ]]);
        $response = file_get_contents($this->origin . $path, false, $context);
        if (!is_string($response) || !preg_match('#^HTTP/\S+ ([0-9]{3}) #', $http_response_header[0] ?? '', $match)) {
            throw new \RuntimeException('Service HTTP request failed; credentials and response withheld');
        }
        return ['status' => (int) $match[1], 'body' => $response, 'headers' => $http_response_header];
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            fclose($this->pipes[2]);
            proc_close($this->process);
            $this->process = null;
        }
    }
}
