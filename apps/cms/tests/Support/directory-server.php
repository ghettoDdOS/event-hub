<?php

declare(strict_types=1);

$directory = $argv[1];
$context = stream_context_create(['ssl' => [
    'local_cert' => $directory . '/cert.pem', 'local_pk' => $directory . '/key.pem',
    'verify_peer' => false,
]]);
$server = stream_socket_server('tls://127.0.0.1:0', $error, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    exit(1);
}
$address = stream_socket_get_name($server, false);
echo json_encode(['port' => (int) substr($address, strrpos($address, ':') + 1)], JSON_THROW_ON_ERROR) . "\n";
flush();
while (true) {
    $client = @stream_socket_accept($server, 30);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 3);
    $request = trim((string) fgets($client, 4096));
    $headers = [];
    while (($line = fgets($client, 4096)) !== false && trim($line) !== '') {
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower($name)] = trim($value);
    }
    $parts = explode(' ', $request);
    $uri = $parts[1] ?? '';
    $state = json_decode(file_get_contents($directory . '/state.json'), true, 32, JSON_THROW_ON_ERROR);
    if (isset($state['remaining'])) {
        if ($state['remaining'] <= 0) {
            $state['status'] = 503;
        }
        file_put_contents($directory . '/state.json', json_encode(array_replace($state, ['remaining' => $state['remaining'] - 1]), JSON_THROW_ON_ERROR));
    }
    $authenticated = hash_equals('Bearer ' . getenv('CMS_TEST_DIRECTORY_KEY'), $headers['authorization'] ?? '');
    file_put_contents($directory . '/observed.json', json_encode([
        'method' => $parts[0] ?? '', 'uri' => $uri, 'authenticated' => $authenticated,
        'cookies' => isset($headers['cookie']), 'requestId' => $headers['x-request-id'] ?? '',
    ], JSON_THROW_ON_ERROR));
    if (isset($state['delay'])) {
        usleep((int) $state['delay']);
    }
    $status = !$authenticated ? 401 : ($state['status'] ?? 200);
    if (isset($state['raw'])) {
        $body = $state['raw'];
    } elseif (str_contains(parse_url($uri, PHP_URL_PATH), '/organizers/')) {
        $id = rawurldecode(basename(parse_url($uri, PHP_URL_PATH)));
        $matches = array_values(array_filter($state['items'] ?? [], static fn(array $item): bool => $item['id'] === $id));
        $body = json_encode($matches[0] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if ($matches === []) {
            $status = 404;
        }
    } else {
        $body = json_encode(['items' => $state['items'] ?? [], 'nextCursor' => $state['nextCursor'] ?? null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
    $location = isset($state['location']) ? 'Location: ' . $state['location'] . "\r\n" : '';
    @fwrite($client, "HTTP/1.1 $status Fixture\r\nContent-Type: " . ($state['type'] ?? 'application/json') . "\r\nCache-Control: no-store\r\n$location" . 'Content-Length: ' . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    fclose($client);
}
