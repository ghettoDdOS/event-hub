<?php

declare(strict_types=1);

namespace App\Module\Catalog;

use App\Module\Booking\RegistrationWindow;
use App\Module\Content\KnownConditions;

final class Availability
{
    /** @return array{visibility: 'full', eventId: string, serverNow: string, timeZone: string, startsAt: string, registrationOpensAt: string, registrationClosesAt: string, registrationState: string, remainingPlaces: int} */
    public static function project(KnownConditions $event, string $timeZone, \DateTimeImmutable $now, int $used): array
    {
        $remaining = max(0, $event->capacity - $used);

        return [
            'visibility' => 'full',
            'eventId' => $event->eventId,
            'serverNow' => self::instant($now),
            'timeZone' => $timeZone,
            'startsAt' => self::instant($event->startsAt),
            'registrationOpensAt' => self::instant($event->registrationOpensAt),
            'registrationClosesAt' => self::instant(RegistrationWindow::closesAt($event)),
            'registrationState' => match (true) {
                'published' !== $event->status => 'withdrawn',
                $now < $event->registrationOpensAt => 'notOpen',
                !RegistrationWindow::isOpen($event, $now) => 'closed',
                0 === $remaining => 'soldOut',
                default => 'open',
            },
            'remainingPlaces' => $remaining,
        ];
    }

    private static function instant(\DateTimeImmutable $value): string
    {
        return $value->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
