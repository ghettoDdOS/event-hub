<?php

declare(strict_types=1);

namespace App\Module\Background\DTO;

final readonly class BackgroundMessage
{
    public function __construct(
        public string $intentId,
        public string $type,
        public int $schemaVersion,
        public string $referenceId,
    ) {
    }
}
