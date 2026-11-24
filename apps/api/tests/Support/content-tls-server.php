<?php

declare(strict_types=1);

$directory = $argv[1];
$context = stream_context_create(['ssl' => [
    'local_cert' => $directory.'/cert.pem', 'local_pk' => $directory.'/key.pem',
]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $error, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if (false === $server) {
    exit(1);
}
$address = stream_socket_get_name($server, false);
echo json_encode(['port' => (int) substr($address, strrpos($address, ':') + 1)], JSON_THROW_ON_ERROR)."\n";
flush();
while (true) {
    $client = stream_socket_accept($server, 10);
    if (false === $client) {
        continue;
    }
    stream_set_timeout($client, 2);
    if (true !== @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        fclose($client);
        continue;
    }
    $request = explode(' ', trim((string) fgets($client, 4096)));
    $headers = [];
    while (($line = fgets($client, 4096)) !== false && '' !== trim($line)) {
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower($name)] = trim($value);
    }
    $length = (int) ($headers['content-length'] ?? 0);
    $payload = '';
    while (strlen($payload) < $length) {
        $payload .= fread($client, $length - strlen($payload));
    }
    $state = json_decode(file_get_contents($directory.'/state.json'), true, 32, JSON_THROW_ON_ERROR);
    $manifest = $state['source']['manifest'];
    $isManifest = ($request[0] ?? '') === 'POST' && ($request[1] ?? '') === '/internal/content/v1/snapshots';
    $page = (int) basename($request[1] ?? '');
    $valid = ($headers['authorization'] ?? '') === 'Bearer fixture-read-key'
        && !isset($headers['cookie'])
        && ($isManifest ? json_decode($payload, true) === ['pageSize' => 100]
            : ($headers['x-snapshot-token'] ?? '') === $manifest['token']);
    file_put_contents($directory.'/observed.jsonl', json_encode(['valid' => $valid, 'manifest' => $isManifest], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
    $status = $valid ? 200 : 401;
    $body = $isManifest ? json_encode($manifest, JSON_THROW_ON_ERROR) : ($state['source']['pages'][$page] ?? '');
    $extra = '';
    if ('redirect' === $state['mode']) {
        $status = 302;
        $extra .= "Location: https://127.0.0.1:1/never\r\n";
    } elseif ('unavailable' === $state['mode']) {
        $status = 503;
    } elseif ('oversized' === $state['mode']) {
        $body = str_repeat('x', 1048577);
    } elseif ('slow' === $state['mode']) {
        usleep(300000);
    }
    if ('gzip' === $state['mode']) {
        $body = gzencode($body);
        $extra .= "Content-Encoding: gzip\r\n";
    }
    @fwrite($client, "HTTP/1.1 $status Fixture\r\nContent-Type: application/json\r\n$extra".
        'Content-Length: '.strlen($body)."\r\nConnection: close\r\n\r\n".$body);
    fclose($client);
}
