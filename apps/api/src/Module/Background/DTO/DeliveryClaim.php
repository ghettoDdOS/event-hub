<?php

declare(strict_types=1);

namespace App\Module\Background\DTO;

final readonly class DeliveryClaim
{
    public function __construct(
        public string $consumer,
        public string $intentId,
        public string $owner,
        public int $fencingToken,
        public int $attempt,
    ) {
    }
}
