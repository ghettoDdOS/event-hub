<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\DTO\BookingRequest;
use App\Module\Booking\RegistrationWindow;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\KnownConditions;
use App\Module\Content\RescheduleIntentReader;
use App\Module\Content\UnknownEvent;
use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Payment\Service\PaymentCreationIntent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;

/**
 * @phpstan-type Price array{unitPriceMinor: int, totalMinor: int, currency: 'RUB'}
 * @phpstan-type Acceptance array{orderId: string, eventId: string, createdAt: string, serverNow: string, state: array{status: 'confirmed'}|array{status: 'held', holdExpiresAt: string}, price: Price}
 */
final readonly class CreateBooking
{
    private const string OPERATION = 'booking.create';
    private const int MAX_TOTAL_MINOR = 99999999999;
    private const string ACTIVE = "status IN ('held', 'confirmed')";
    private const string INSTANT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        private Connection $db,
        private EventConditionsProvider $conditions,
        private AccountAccess $accounts,
        private FreeBookingConfirmation $confirmation,
        private PaymentCreationIntent $payment,
    ) {
    }

    /** @param array<array-key, mixed> $input
     *
     * @return Acceptance
     */
    public function place(AccountPrincipal $owner, #[\SensitiveParameter] array $input, #[\SensitiveParameter] string $key): array
    {
        if (1 !== preg_match('/\A[A-Za-z0-9._~-]{1,128}\z/', $key)) {
            throw new BookingRejected('INVALID_IDEMPOTENCY_KEY');
        }
        $request = BookingRequest::fromInput($input);
        $digest = $request->digest();

        try {
            return $this->conditions->withLocked($request->eventId, function (KnownConditions $event) use ($owner, $request, $key, $digest): array {
                $account = $this->accounts->lockCurrentAccount($owner) ?? throw new BookingRejected('AUTHENTICATION_REQUIRED');
                if (!$account['emailVerified']) {
                    throw new BookingRejected('EMAIL_VERIFICATION_REQUIRED');
                }

                $id = $this->claim($owner->id, $key, $digest);
                if (null === $id) {
                    return $this->replay($owner->id, $key, $digest);
                }

                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                $price = $this->checkGroup($event, $request, $now);

                $locale = $request->locale ?? $account['locale'];
                $acceptance = $this->save($id, $event, $request, $owner, $locale, $price, $now);
                if (0 === $event->priceMinor) {
                    $this->confirmation->enqueue($id, $event, $request, $account, $locale);
                } elseif (!$this->payment->append($id, $price['totalMinor'], $locale)) {
                    throw new BookingRejected('BOOKING_UNAVAILABLE');
                }

                return $acceptance;
            });
        } catch (UnknownEvent) {
            throw new BookingRejected('EVENT_NOT_FOUND');
        } catch (DriverException $e) {
            if (\in_array($e->getSQLState(), ['55P03', '57014', '40001', '40P01'], true)) {
                throw new BookingRejected('BOOKING_UNAVAILABLE');
            }
            throw $e;
        }
    }

    /**
     * This read waives admission limits only; the command rechecks authorization and the receipt under the event lock.
     *
     * @param array<array-key, mixed> $input
     */
    public function isAcceptedReplay(AccountPrincipal $actor, #[\SensitiveParameter] array $input, #[\SensitiveParameter] string $key): bool
    {
        if (1 !== preg_match('/\A[A-Za-z0-9._~-]{1,128}\z/', $key)) {
            throw new BookingRejected('INVALID_IDEMPOTENCY_KEY');
        }
        try {
            $digest = $this->db->fetchOne(<<<'SQL'
                SELECT encode(request_digest, 'hex') FROM public.command_receipt
                WHERE actor_id=? AND operation=? AND idempotency_key=? AND result_status=201
                SQL, [$actor->id, self::OPERATION, $key]);
        } catch (DriverException) {
            throw new BookingRejected('BOOKING_UNAVAILABLE');
        }

        return \is_string($digest) && hash_equals($digest, BookingRequest::fromInput($input)->digest());
    }

    private function claim(string $ownerId, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $digest): ?string
    {
        // The generated result ID is provisional until the shared commit succeeds.
        try {
            $id = $this->db->fetchOne(<<<'SQL'
                INSERT INTO public.command_receipt (actor_id, operation, idempotency_key, request_digest, result_id, result_status)
                VALUES (?, ?, ?, decode(?, 'hex'), gen_random_uuid(), 201)
                ON CONFLICT (actor_id, operation, idempotency_key) DO NOTHING
                RETURNING result_id
                SQL, [$ownerId, self::OPERATION, $key, $digest]);
        } catch (DriverException $e) {
            if ('55P03' === $e->getSQLState()) {
                throw new BookingRejected('COMMAND_IN_PROGRESS');
            }
            throw $e;
        }

        return match (true) {
            false === $id => null,
            \is_string($id) => $id,
            default => throw new \UnexpectedValueException('Invalid command result ID.'),
        };
    }

    /** @return Acceptance */
    private function replay(string $ownerId, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $digest): array
    {
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT encode(r.request_digest, 'hex') AS digest, o.id, o.event_id, o.created_at, o.hold_expires_at,
                   o.unit_price_minor, o.total_minor
            FROM public.command_receipt r
            JOIN public.booking_order o ON o.id = r.result_id AND o.owner_id = r.actor_id
            WHERE r.actor_id = ? AND r.operation = ? AND r.idempotency_key = ? AND r.result_status = 201
            SQL, [$ownerId, self::OPERATION, $key]);
        if (false === $row || !\is_string($row['digest'])) {
            throw new \UnexpectedValueException('Missing accepted booking result.');
        }
        if (!hash_equals($row['digest'], $digest)) {
            throw new BookingRejected('IDEMPOTENCY_KEY_REUSED');
        }
        if (!\is_string($row['id']) || !\is_string($row['event_id']) || !\is_string($row['created_at'])
            || (null !== $row['hold_expires_at'] && !\is_string($row['hold_expires_at']))
            || !\is_int($row['unit_price_minor']) || !\is_int($row['total_minor'])) {
            throw new \UnexpectedValueException('Invalid accepted booking result.');
        }
        $utc = new \DateTimeZone('UTC');
        $createdAt = (new \DateTimeImmutable($row['created_at']))->setTimezone($utc)->format(self::INSTANT);
        $expiry = null === $row['hold_expires_at'] ? null : (new \DateTimeImmutable($row['hold_expires_at']))->setTimezone($utc)->format(self::INSTANT);

        // A paid order originally held its seats even if its current state is confirmed or expired.
        return self::acceptance($row['id'], $row['event_id'], $createdAt, $expiry, [
            'unitPriceMinor' => $row['unit_price_minor'], 'totalMinor' => $row['total_minor'], 'currency' => 'RUB',
        ]);
    }

    /** @return Price */
    private function checkGroup(KnownConditions $event, BookingRequest $request, \DateTimeImmutable $now): array
    {
        if (!RegistrationWindow::isOpen($event, $now)) {
            throw new BookingRejected('BOOKING_CLOSED');
        }
        $size = \count($request->participants);
        $total = $event->priceMinor * $size;
        if ($total > self::MAX_TOTAL_MINOR) {
            throw new BookingRejected('ORDER_TOTAL_TOO_HIGH');
        }
        $price = ['unitPriceMinor' => $event->priceMinor, 'totalMinor' => $total, 'currency' => 'RUB'];
        if ($event->priceMinor !== $request->confirmedPriceMinor) {
            throw new BookingRejected('PRICE_CHANGED', currentPrice: $price);
        }

        // A deadline does not release a seat until the held rows transition together.
        $used = $this->db->fetchOne('SELECT COUNT(*) FROM public.booking_registration WHERE event_id = ? AND '.self::ACTIVE, [$event->eventId]);
        if (!\is_int($used)) {
            throw new \UnexpectedValueException('Invalid occupied seat count.');
        }
        if ($event->capacity - $used < $size) {
            throw new BookingRejected('INSUFFICIENT_CAPACITY');
        }
        foreach ($request->participants as $participant) {
            if (false !== $this->db->fetchOne('SELECT 1 FROM public.booking_registration WHERE event_id = ? AND email_key = ? AND '.self::ACTIVE,
                [$event->eventId, $participant['email']->comparisonKey])) {
                throw new BookingRejected('ATTENDEE_ALREADY_REGISTERED');
            }
        }

        return $price;
    }

    /**
     * @param Price $price
     *
     * @return Acceptance
     */
    private function save(string $id, KnownConditions $event, BookingRequest $request, AccountPrincipal $owner, string $locale, array $price, \DateTimeImmutable $now): array
    {
        $createdAt = $now->format(self::INSTANT);
        $expiry = 0 === $price['unitPriceMinor'] ? null : $now->add(new \DateInterval('PT900S'))->format(self::INSTANT);
        $status = null === $expiry ? 'confirmed' : 'held';
        $confirmedAt = null === $expiry ? $createdAt : null;

        $this->db->executeStatement(<<<'SQL'
            INSERT INTO public.booking_order
                (id, event_id, owner_id, status, currency, unit_price_minor, total_minor, participant_count,
                 content_generation, event_starts_at, created_at, hold_expires_at, confirmed_at)
            VALUES (?, ?, ?, ?, 'RUB', ?, ?, ?, ?, ?, ?, ?, ?)
            SQL, [$id, $event->eventId, $owner->id, $status, $price['unitPriceMinor'], $price['totalMinor'], \count($request->participants),
            $event->generation, $event->startsAt->format(\DateTimeInterface::ATOM), $createdAt, $expiry, $confirmedAt]);

        foreach ($request->participants as $participant) {
            $this->db->executeStatement(<<<'SQL'
                WITH registration AS (
                    INSERT INTO public.booking_registration
                        (order_id, event_id, email_key, delivery_email, display_name, locale, status, unit_price_minor, created_at, confirmed_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id, event_id, created_at
                )
                INSERT INTO public.booking_registration_period (registration_id, event_id, source, start_generation, started_at)
                SELECT id, event_id, ?, ?, created_at FROM registration
                SQL, [$id, $event->eventId, $participant['email']->comparisonKey, $participant['email']->deliveryAddress,
                $participant['name'], $participant['locale'] ?? $locale, $status, $price['unitPriceMinor'], $createdAt, $confirmedAt,
                RescheduleIntentReader::SOURCE, $event->generation]);
        }

        return self::acceptance($id, $event->eventId, $createdAt, $expiry, $price);
    }

    /**
     * @param Price $price
     *
     * @return Acceptance
     */
    private static function acceptance(string $id, string $eventId, string $createdAt, ?string $expiry, array $price): array
    {
        return [
            'orderId' => $id,
            'eventId' => $eventId,
            'createdAt' => $createdAt,
            'serverNow' => $createdAt,
            'state' => null === $expiry ? ['status' => 'confirmed'] : ['status' => 'held', 'holdExpiresAt' => $expiry],
            'price' => $price,
        ];
    }
}
