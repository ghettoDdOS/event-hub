<?php

declare(strict_types=1);

use App\Tests\Support\ContentSnapshotFixture;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

it('provides scoped external clients from environment configuration', function (): void {
    self::bootKernel();
    foreach (['cms.client', 'gateway.client', 'partner.client'] as $id) {
        expect(self::getContainer()->get('test.'.$id))->toBeInstanceOf(HttpClientInterface::class);
    }
});

it('rejects a missing required external origin when resolving its client', function (): void {
    $previous = $_SERVER['CMS_API_URL'];
    unset($_SERVER['CMS_API_URL'], $_ENV['CMS_API_URL']);
    putenv('CMS_API_URL');
    try {
        self::bootKernel();
        expect(fn () => self::getContainer()->get('test.cms.client'))
            ->toThrow(Symfony\Component\DependencyInjection\Exception\EnvNotFoundException::class, 'CMS_API_URL');
    } finally {
        $_SERVER['CMS_API_URL'] = $_ENV['CMS_API_URL'] = $previous;
    }
});

it('trusts the temporary CMS CA only on the scoped test client', function (): void {
    $directory = sys_get_temp_dir().'/eh-cms-ca-'.bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $server = new Process([PHP_BINARY, 'tests/Support/content-tls-server.php', $directory], dirname(__DIR__, 2));
    $previous = array_intersect_key($_SERVER, array_flip(['CMS_API_URL', 'CMS_TEST_CA_FILE']));
    try {
        $options = ['config' => dirname(__DIR__).'/Fixtures/content-tls.cnf', 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
        $key = openssl_pkey_new($options);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key, $options), null, $key, 1, $options);
        openssl_pkey_export($key, $private, options: $options);
        openssl_x509_export($certificate, $public);
        file_put_contents($directory.'/key.pem', $private);
        chmod($directory.'/key.pem', 0600);
        file_put_contents($directory.'/cert.pem', $public);
        file_put_contents($directory.'/state.json', json_encode(['source' => ContentSnapshotFixture::snapshot(), 'mode' => 'normal'], JSON_THROW_ON_ERROR));

        $server->start();
        expect($server->waitUntil(static fn (string $type, string $output): bool => str_contains($output, '"port"')))->toBeTrue();
        $ready = json_decode(trim($server->getOutput()), true, 8, JSON_THROW_ON_ERROR);
        $_SERVER['CMS_API_URL'] = $_ENV['CMS_API_URL'] = 'https://127.0.0.1:'.$ready['port'];
        $_SERVER['CMS_TEST_CA_FILE'] = $_ENV['CMS_TEST_CA_FILE'] = $directory.'/cert.pem';
        self::bootKernel();
        $cms = self::getContainer()->get('test.cms.client');
        $path = '/internal/content/v1/snapshots';
        expect($cms->request('POST', $_SERVER['CMS_API_URL'].$path)->getStatusCode())->toBe(401)
            ->and(fn () => self::getContainer()->get('test.gateway.client')->request('POST', $_SERVER['CMS_API_URL'].$path)->getStatusCode())
            ->toThrow(TransportException::class, 'certificate')
            ->and(fn () => $cms->request('POST', 'https://localhost:'.$ready['port'].$path)->getStatusCode())
            ->toThrow(TransportException::class, 'certificate');
    } finally {
        foreach (['CMS_API_URL', 'CMS_TEST_CA_FILE'] as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
            if (isset($previous[$name])) {
                $_SERVER[$name] = $_ENV[$name] = $previous[$name];
            }
        }
        $server->stop();
        foreach (['key.pem', 'cert.pem', 'state.json', 'observed.jsonl'] as $file) {
            if (is_file($directory.'/'.$file)) {
                unlink($directory.'/'.$file);
            }
        }
        rmdir($directory);
    }
});
