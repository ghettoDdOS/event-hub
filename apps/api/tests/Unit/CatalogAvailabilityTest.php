<?php

declare(strict_types=1);

use App\Module\Booking\RegistrationWindow;
use App\Module\Catalog\Availability;
use App\Module\Content\KnownConditions;

it('uses absolute registration boundaries and never advertises negative places', function (
    int $price, string $status, string $now, int $used, string $state, int $remaining,
): void {
    $event = new KnownConditions('00000000-0000-4000-8000-000000000003', 2, $status,
        new DateTimeImmutable('2030-01-01T12:00:00Z'), new DateTimeImmutable('2030-01-01T10:00:00Z'), 2, $price);
    $projection = Availability::project($event, 'Europe/Moscow', new DateTimeImmutable("2030-01-01T{$now}Z"), $used);

    expect($projection)->toMatchArray([
        'registrationClosesAt' => 0 === $price ? '2030-01-01T12:00:00.000000Z' : '2030-01-01T11:45:00.000000Z',
        'registrationState' => $state,
        'remainingPlaces' => $remaining,
    ]);
})->with([
    [1, 'published', '09:59:59.999999', 0, 'notOpen', 2],
    [1, 'published', '10:00:00', 1, 'open', 1],
    [1, 'published', '11:44:59.999999', 0, 'open', 2],
    [1, 'published', '11:45:00', 0, 'closed', 2],
    [0, 'published', '11:45:00', 0, 'open', 2],
    [0, 'published', '12:00:00', 0, 'closed', 2],
    [1, 'published', '11:30:00', 3, 'soldOut', 0],
    [0, 'archived', '11:30:00', 1, 'withdrawn', 1],
]);

it('does not truncate fractional seconds in the shared paid registration deadline', function (): void {
    $start = new DateTimeImmutable('2030-01-01T12:00:00.500000Z');
    $event = new KnownConditions('00000000-0000-4000-8000-000000000003', 2, 'published',
        $start, new DateTimeImmutable('2030-01-01T10:00:00Z'), 2, 1);
    $before = new DateTimeImmutable('2030-01-01T11:45:00.499999Z');
    $exact = new DateTimeImmutable('2030-01-01T11:45:00.500000Z');

    expect(RegistrationWindow::isOpen($event, $before))->toBeTrue()
        ->and(RegistrationWindow::isOpen($event, $exact))->toBeFalse()
        ->and(Availability::project($event, 'UTC', $before, 0)['registrationState'])->toBe('open')
        ->and(Availability::project($event, 'UTC', $exact, 0)['registrationState'])->toBe('closed');
});
