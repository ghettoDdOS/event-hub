<?php

declare(strict_types=1);

namespace App\Module\Identity;

enum AccountProofPurpose: string
{
    case VerifyEmail = 'verify_email';
    case ResetPassword = 'reset_password';
}
