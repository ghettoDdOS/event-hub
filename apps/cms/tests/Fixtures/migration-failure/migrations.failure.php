<?php

return [
    'migration_dir' => __DIR__ . '/versions',
    'migration_dir_absolute' => true,
    'migration_table' => getenv('CMS_GATE_MIGRATION_TABLE'),
    'console_user' => false,
    'console_auth_events_disable' => false,
];
