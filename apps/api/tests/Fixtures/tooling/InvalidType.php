<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

final class InvalidType
{
    public function broken(): int
    {
        return 'wrong';
    }
}
