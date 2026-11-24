<?php

declare(strict_types=1);

namespace App\Module\Content;

final readonly class RescheduleCursor
{
    public function __construct(public int $generation, public string $eventId)
    {
        if ($generation < 1 || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $eventId)) {
            throw new \InvalidArgumentException('Invalid reschedule cursor.');
        }
    }
}
