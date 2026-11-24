<?php

declare(strict_types=1);

namespace App\Module\Identity;

enum RoleChangeResult
{
    case Accepted;
    case Forbidden;
    case MissingAccount;
    case IneligibleAccount;
}
