<?php

declare(strict_types=1);

namespace App\Module\Identity;

enum ManagedRole: string
{
    case Admin = 'admin';
    case Organizer = 'organizer';
}
