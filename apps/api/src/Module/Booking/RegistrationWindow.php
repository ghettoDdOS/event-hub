<?php

declare(strict_types=1);

namespace App\Module\Booking;

use App\Module\Content\KnownConditions;

final class RegistrationWindow
{
    public static function closesAt(KnownConditions $event): \DateTimeImmutable
    {
        return $event->priceMinor > 0 ? $event->startsAt->sub(new \DateInterval('PT900S')) : $event->startsAt;
    }

    public static function isOpen(KnownConditions $event, \DateTimeImmutable $now): bool
    {
        return 'published' === $event->status && $now >= $event->registrationOpensAt && $now < self::closesAt($event);
    }
}
