<?php

require '/app/bootstrap/MigrationProcess.php';
exit(\EventHub\Cms\Bootstrap\MigrationProcess::run(
    [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'memory_limit=512M', __DIR__ . '/console.php'],
));
