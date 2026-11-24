<?php

declare(strict_types=1);

namespace App\Module\Identity;

final class OrganizerDirectoryUnavailable extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Organizer directory unavailable.');
    }
}
