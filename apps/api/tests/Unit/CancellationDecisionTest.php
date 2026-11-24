<?php

declare(strict_types=1);

use App\Module\Booking\Service\CancelBooking;

it('includes exactly 86400 elapsed seconds, but not one microsecond less', function (): void {
    $start = new DateTimeImmutable('2026-11-26T00:00:00.123456+03:00');
    expect(CancelBooking::refundWindowOpen(new DateTimeImmutable('2026-11-24T21:00:00.123456Z'), $start))->toBeTrue()
        ->and(CancelBooking::refundWindowOpen(new DateTimeImmutable('2026-11-24T21:00:00.123457Z'), $start))->toBeFalse();
});
