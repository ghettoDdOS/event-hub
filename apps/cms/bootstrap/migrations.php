<?php

declare(strict_types=1);

use EventHub\Cms\Bootstrap\MigrationProcess;

$command = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || !in_array($command, ['install', 'up', 'list', 'config', 'demo'], true) || count($argv) !== 2) {
    fwrite(STDERR, "Use migrations install, up, list, config or demo from the CMS CLI\n");
    exit(1);
}
if ($command === 'demo' && getenv('CMS_ALLOW_DEMO_CONTENT') !== 'yes') {
    fwrite(STDERR, "Demo content requires explicit test opt in\n");
    exit(1);
}
if (!is_file('/app/vendor/autoload.php')) {
    fwrite(STDERR, "Prepare locked Composer dependencies before running migrations\n");
    exit(1);
}
require __DIR__ . '/MigrationProcess.php';
exit(MigrationProcess::run([
    PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'opcache.revalidate_freq=0', '-d', 'memory_limit=512M',
    __DIR__ . '/migration-worker.php', $command,
]));
