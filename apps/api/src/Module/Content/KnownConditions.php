<?php

declare(strict_types=1);

namespace App\Module\Content;

final readonly class KnownConditions
{
    public function __construct(
        public string $eventId,
        public int $generation,
        public string $status,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $registrationOpensAt,
        public int $capacity,
        public int $priceMinor,
    ) {
    }

    public function registrationIsOpen(\DateTimeImmutable $now): bool
    {
        return 'published' === $this->status && $now >= $this->registrationOpensAt
            && $now->getTimestamp() < $this->startsAt->getTimestamp() - ($this->priceMinor > 0 ? 900 : 0);
    }
}
