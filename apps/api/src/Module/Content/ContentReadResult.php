<?php

declare(strict_types=1);

namespace App\Module\Content;

final readonly class ContentReadResult
{
    /** @param list<array{id: string, kind: string, ...}> $documents */
    public function __construct(
        public int $generation,
        public array $documents,
        public ?string $nextAfter = null,
    ) {
    }
}
