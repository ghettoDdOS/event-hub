<?php

declare(strict_types=1);

namespace App\Module\Content;

final readonly class RescheduleIntent
{
    public function __construct(
        public string $source,
        public int $generation,
        public string $eventId,
        public \DateTimeImmutable $previousStart,
        public \DateTimeImmutable $newStart,
    ) {
    }
}
