<?php

declare(strict_types=1);

namespace App\Module\Identity;

final class InvalidOrganizerCursor extends \InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('Invalid organizer search continuation.');
    }
}
