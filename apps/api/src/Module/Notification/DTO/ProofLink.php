<?php

declare(strict_types=1);

namespace App\Module\Notification\DTO;

final readonly class ProofLink
{
    public function __construct(
        #[\SensitiveParameter] public string $url,
        public \DateTimeImmutable $expiresAt,
    ) {
        if (!str_starts_with($url, 'https://') || \strlen($url) > 2048 || !filter_var($url, \FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Invalid notification proof link.');
        }
    }
}
