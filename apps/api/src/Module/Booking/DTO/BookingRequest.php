<?php

declare(strict_types=1);

namespace App\Module\Booking\DTO;

use App\Module\Identity\CanonicalEmail;

final readonly class BookingRequest
{
    /** @param non-empty-list<array{name: string, email: CanonicalEmail, locale: 'ru'|'en'|null}> $participants */
    private function __construct(
        public string $eventId,
        public int $confirmedPriceMinor,
        public ?string $locale,
        public array $participants,
    ) {
    }

    /** @param array<array-key, mixed> $input */
    public static function fromInput(#[\SensitiveParameter] array $input): self
    {
        $extra = array_diff_key($input, array_flip(['eventId', 'confirmedPriceMinor', 'locale', 'participants']));
        if ([] !== $extra) {
            throw new BookingRejected('VALIDATION_FAILED', 'body');
        }
        $eventId = $input['eventId'] ?? null;
        if (!\is_string($eventId) || 1 !== preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $eventId)) {
            throw new BookingRejected('VALIDATION_FAILED', 'eventId');
        }
        $price = $input['confirmedPriceMinor'] ?? null;
        if (!\is_int($price) && !(\is_float($price) && floor($price) === $price)) {
            throw new BookingRejected('VALIDATION_FAILED', 'confirmedPriceMinor');
        }
        if ($price < 0 || $price > 9007199254740991) {
            throw new BookingRejected('VALIDATION_FAILED', 'confirmedPriceMinor');
        }

        $group = $input['participants'] ?? null;
        if (!\is_array($group) || !array_is_list($group) || [] === $group || \count($group) > 3) {
            throw new BookingRejected('VALIDATION_FAILED', 'participants');
        }
        $locale = self::locale($input, '');
        $participants = [];
        $seen = [];
        foreach ($group as $index => $participant) {
            $path = "participants[$index]";
            if (!\is_array($participant) || [] !== array_diff_key($participant, array_flip(['name', 'email', 'locale']))) {
                throw new BookingRejected('VALIDATION_FAILED', $path);
            }
            $name = $participant['name'] ?? null;
            if (!\is_string($name) || 1 !== preg_match('/\A[^\p{Cc}]{1,128}\z/u', $name) || 0 !== preg_match('/\A[\p{Z}\s]+\z/u', $name)) {
                throw new BookingRejected('VALIDATION_FAILED', $path.'.name');
            }
            $address = $participant['email'] ?? null;
            try {
                $email = \is_string($address) ? CanonicalEmail::fromInput($address) : throw new \InvalidArgumentException();
            } catch (\InvalidArgumentException) {
                throw new BookingRejected('VALIDATION_FAILED', $path.'.email');
            }
            if (isset($seen[$email->comparisonKey])) {
                throw new BookingRejected('VALIDATION_FAILED', $path.'.email');
            }
            $seen[$email->comparisonKey] = true;
            $participants[] = ['name' => $name, 'email' => $email, 'locale' => self::locale($participant, $path.'.')];
        }

        return new self(strtolower($eventId), (int) $price, $locale, $participants);
    }

    public function digest(): string
    {
        $participants = array_map(static fn (array $participant): array => [
            $participant['name'], $participant['email']->deliveryAddress, $participant['locale'],
        ], $this->participants);

        return hash('sha256', json_encode(
            [1, $this->eventId, $this->confirmedPriceMinor, $this->locale, $participants],
            \JSON_THROW_ON_ERROR,
        ));
    }

    /** @param array<array-key, mixed> $input
     *
     * @return 'ru'|'en'|null
     */
    private static function locale(array $input, string $path): ?string
    {
        if (!\array_key_exists('locale', $input)) {
            return null;
        }
        $locale = $input['locale'];

        return 'en' === $locale || 'ru' === $locale ? $locale : throw new BookingRejected('VALIDATION_FAILED', $path.'locale');
    }
}
