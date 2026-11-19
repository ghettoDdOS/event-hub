<?php

declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0');
if (false === $server) {
    throw new RuntimeException('Cannot start isolated PostgreSQL handshake fixture.');
}
echo stream_socket_get_name($server, false)."\n";
flush();
$connection = stream_socket_accept($server, 10);
if (false === $connection) {
    throw new RuntimeException('No PostgreSQL connection received.');
}
stream_set_timeout($connection, 5);
$header = stream_get_contents($connection, 8);
if (false === $header || 8 !== strlen($header) || 196608 !== unpack('Nversion', substr($header, 4))['version']) {
    throw new RuntimeException('Expected an unencrypted PostgreSQL startup packet.');
}
echo "startup received\n";
flush();
// Bound the RED run without completing or rejecting the PostgreSQL handshake.
sleep(10);
fclose($connection);
fclose($server);
