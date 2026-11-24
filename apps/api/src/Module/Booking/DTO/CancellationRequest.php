<?php

declare(strict_types=1);

namespace App\Module\Booking\DTO;

final readonly class CancellationRequest
{
    private const string UUID = '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i';

    /** @param non-empty-list<string>|null $registrationIds */
    private function __construct(public string $orderId, public ?array $registrationIds)
    {
    }

    /** @param array<array-key, mixed> $input */
    public static function fromInput(string $id, #[\SensitiveParameter] array $input): self
    {
        if (1 !== preg_match(self::UUID, $id)) {
            throw new BookingRejected('INVALID_ORDER_ID');
        }
        if (['scope' => 'whole'] === $input) {
            return new self(strtolower($id), null);
        }
        if (2 !== \count($input) || 'selected' !== ($input['scope'] ?? null)) {
            throw new BookingRejected('VALIDATION_FAILED', field: 'scope');
        }
        $items = $input['registrationIds'] ?? null;
        if (!\is_array($items) || !array_is_list($items) || [] === $items || \count($items) > 3) {
            throw new BookingRejected('VALIDATION_FAILED', field: 'registrationIds');
        }
        $normalized = [];
        foreach ($items as $item) {
            if (!\is_string($item) || 1 !== preg_match(self::UUID, $item)) {
                throw new BookingRejected('VALIDATION_FAILED', field: 'registrationIds');
            }
            $normalized[] = strtolower($item);
        }
        if (\count(array_unique($normalized)) !== \count($items)) {
            throw new BookingRejected('VALIDATION_FAILED', field: 'registrationIds');
        }
        sort($normalized, \SORT_STRING);

        return new self(strtolower($id), $normalized);
    }

    public function digest(): string
    {
        return hash('sha256', json_encode([$this->orderId, $this->registrationIds], \JSON_THROW_ON_ERROR));
    }
}
