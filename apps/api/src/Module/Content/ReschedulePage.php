<?php

declare(strict_types=1);

namespace App\Module\Content;

final readonly class ReschedulePage
{
    /** @param list<RescheduleIntent> $items */
    public function __construct(public array $items, public ?RescheduleCursor $nextCursor)
    {
    }
}
