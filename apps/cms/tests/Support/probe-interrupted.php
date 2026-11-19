<?php

declare(strict_types=1);

if (!str_ends_with(getenv('CMS_DB_NAME') ?: '', '_test')) {
    throw new RuntimeException('Interruption probe requires an isolated _test database');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(getenv('CMS_DB_HOST'), getenv('CMS_DB_USER'), getenv('CMS_DB_PASSWORD'), getenv('CMS_DB_NAME'));
$tables = $db->query('SHOW TABLES')->fetch_all(MYSQLI_NUM);
$marker = '/var/lib/eventhub-cms/install-started';
$snapshot = '/var/lib/eventhub-cms/interruption-test.json';
if ($tables === [] || !is_file($marker) || is_file('/var/lib/eventhub-cms/ready')) {
    throw new RuntimeException('Expected a real partial installation with tables and no readiness');
}
$state = [
    'tables' => $tables,
    'modules' => $db->query('SELECT COUNT(*) FROM b_module')->fetch_row()[0],
    'users' => $db->query('SELECT COUNT(*) FROM b_user')->fetch_row()[0],
];
foreach ([
    '/var/www/html/bitrix/.settings.php',
    '/var/www/html/index.php',
    '/var/lib/eventhub-cms/install-state.json',
    $marker,
] as $file) {
    $state[$file] = hash_file('sha256', $file);
}
$encoded = json_encode($state, JSON_THROW_ON_ERROR);
if (($argv[1] ?? '') === 'snapshot') {
    if (file_exists($snapshot)) {
        throw new RuntimeException('Refusing to overwrite interruption snapshot');
    }
    umask(0077);
    file_put_contents($snapshot, $encoded);
    echo "Real interrupted installation captured: nonempty database, no ready marker\n";
} elseif (($argv[1] ?? '') === 'verify') {
    if (!hash_equals(hash_file('sha256', $snapshot), hash('sha256', $encoded))) {
        throw new RuntimeException('Partial database or files changed after refused bootstrap');
    }
    echo "Safe refusal verified: database, installer state and settings unchanged\n";
} else {
    throw new RuntimeException('Use snapshot or verify');
}
