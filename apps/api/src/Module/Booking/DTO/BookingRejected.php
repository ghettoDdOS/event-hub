<?php

declare(strict_types=1);

namespace App\Module\Booking\DTO;

final class BookingRejected extends \RuntimeException
{
    /** @param array{unitPriceMinor: int, totalMinor: int, currency: 'RUB'}|null $currentPrice */
    public function __construct(
        string $code,
        public readonly ?string $field = null,
        public readonly ?array $currentPrice = null,
    ) {
        parent::__construct($code);
    }
}
