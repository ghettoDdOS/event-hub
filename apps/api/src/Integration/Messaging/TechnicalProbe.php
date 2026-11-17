<?php

declare(strict_types=1);

namespace App\Integration\Messaging;

final readonly class TechnicalProbe
{
    public function __construct(public string $marker)
    {
    }
}
