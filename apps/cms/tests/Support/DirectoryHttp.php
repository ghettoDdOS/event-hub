<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class DirectoryHttp
{
    private mixed $process = null;
    private array $pipes = [];
    private readonly string $directory;
    private array $original = [];
    public readonly string $origin;
    public readonly string $key;

    public function __construct()
    {
        $this->directory = '/tmp/eh-directory-' . bin2hex(random_bytes(8));
        if (!mkdir($this->directory, 0700)) {
            throw new \RuntimeException('Directory fixture cannot create private state');
        }
        $this->key = bin2hex(random_bytes(32));
        $options = ['config' => '/app/tests/Fixtures/directory-tls.cnf', 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
        $key = openssl_pkey_new($options);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
        $certificate = openssl_csr_sign($request, null, $key, 1, $options);
        openssl_pkey_export($key, $private, options: $options);
        openssl_x509_export($certificate, $public);
        file_put_contents($this->directory . '/key.pem', $private);
        chmod($this->directory . '/key.pem', 0600);
        file_put_contents($this->directory . '/cert.pem', $public);
        $this->state(['items' => [['id' => 'opaque-A', 'displayName' => 'Organizer A']], 'nextCursor' => null]);
        $this->process = proc_open(
            [PHP_BINARY, '/app/tests/Support/directory-server.php', $this->directory],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $this->pipes,
            env_vars: array_replace(getenv(), ['CMS_TEST_DIRECTORY_KEY' => $this->key]),
        );
        $read = [$this->pipes[1]];
        $write = $except = [];
        if (!is_resource($this->process) || stream_select($read, $write, $except, 5) !== 1) {
            $this->close();
            throw new \RuntimeException('Directory TLS fixture failed to start; diagnostics withheld');
        }
        $ready = json_decode((string) fgets($this->pipes[1]), true, 8, JSON_THROW_ON_ERROR);
        $this->origin = 'https://127.0.0.1:' . $ready['port'];
        foreach ($this->environment() as $name => $value) {
            $this->original[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
    }

    public function environment(): array
    {
        return [
            'CMS_ORGANIZER_DIRECTORY_URL' => $this->origin,
            'CMS_ORGANIZER_DIRECTORY_KEY' => $this->key,
            'CMS_CONTENT_READ_KEY' => bin2hex(random_bytes(32)),
            'CMS_CONTENT_READ_PREVIOUS_KEY' => '',
            'SSL_CERT_FILE' => $this->directory . '/cert.pem',
        ];
    }

    public function state(array $state): void
    {
        file_put_contents($this->directory . '/state.json', json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function observed(): array
    {
        return json_decode(file_get_contents($this->directory . '/observed.json'), true, 16, JSON_THROW_ON_ERROR);
    }

    public function adminRequests(callable $test): void
    {
        $path = $this->directory . '/environment.json';
        file_put_contents($path, json_encode($this->environment(), JSON_THROW_ON_ERROR));
        chmod($path, 0600);
        $events = \Bitrix\Main\EventManager::getInstance();
        $events->registerEventHandlerCompatible('main', 'OnPageStart', 'main', DirectoryRequestGuard::class, 'configure', 1, '/../../../../app/tests/Support/DirectoryRequestGuard.php', [$path]);
        try {
            $test();
        } finally {
            $events->unRegisterEventHandler('main', 'OnPageStart', 'main', DirectoryRequestGuard::class, 'configure', '/../../../../app/tests/Support/DirectoryRequestGuard.php', [$path]);
            unlink($path);
        }
    }

    public function close(): void
    {
        foreach ($this->original as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->original = [];
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            foreach ($this->pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($this->process);
            $this->process = null;
        }
        foreach (['key.pem', 'cert.pem', 'state.json', 'observed.json'] as $file) {
            if (is_file($this->directory . '/' . $file)) {
                unlink($this->directory . '/' . $file);
            }
        }
        rmdir($this->directory);
    }
}
