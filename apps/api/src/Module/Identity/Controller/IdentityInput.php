<?php

declare(strict_types=1);

namespace App\Module\Identity\Controller;

use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

final class IdentityInput
{
    public static function isNewPassword(#[\SensitiveParameter] string $value): bool
    {
        return 1 === preg_match('/\A[^\x00]{12,128}\z/u', $value);
    }

    public static function invalid(ConstraintViolationList $errors, string $field): void
    {
        $errors->add(new ConstraintViolation('Invalid value.', null, [], null, $field, null));
    }
}
