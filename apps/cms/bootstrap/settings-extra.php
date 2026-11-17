<?php

declare(strict_types=1);

return [
    'cookies' => [
        'value' => ['secure' => true, 'http_only' => true, 'samesite' => 'Lax'],
        'readonly' => true,
    ],
    'exception_handling' => [
        'value' => ['debug' => false],
        'readonly' => true,
    ],
];
