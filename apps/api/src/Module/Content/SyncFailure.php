<?php

declare(strict_types=1);

namespace App\Module\Content;

final class SyncFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason = 'invalid_snapshot')
    {
        parent::__construct($reason);
    }
}
