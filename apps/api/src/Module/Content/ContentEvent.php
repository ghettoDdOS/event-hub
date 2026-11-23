<?php

declare(strict_types=1);

namespace App\Module\Content;

final readonly class ContentEvent
{
    /** @param array{id: string, kind: string, ...} $document */
    public function __construct(public int $generation, public array $document)
    {
    }
}
