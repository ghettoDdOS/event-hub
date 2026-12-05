<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\DTO\CancellationRequest;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\KnownConditions;
use App\Module\Content\RescheduleIntentReader;
use App\Module\Content\UnknownEvent;
use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Notification\DTO\Notification;
use App\Module\Notification\Service\NotificationQueue;
use App\Module\Payment\Service\PaymentRefundIntent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-type Accepted array{cancellationId: string, orderId: string, cancelledAt: string, releasedRegistrationIds: list<string>, refund: array{status: string}}
 * @phpstan-type Place array{id: string, emailKey: string, address: string, locale: string, status: string, price: int}
 * @phpstan-type Order array{owner_id: string, status: string, total_minor: int}
 * @phpstan-type Outcome array{status: string, active: non-empty-list<Place>, decision: string, amount: int|null}
 */
final readonly class CancelBooking
{
    private const string OPERATION = 'booking.cancel';
    private const string INSTANT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        private Connection $db,
        private EventConditionsProvider $conditions,
        private AccountAccess $accounts,
        private PaymentRefundIntent $refunds,
        private NotificationQueue $notifications,
        private Clock $clock,
        #[Autowire('%env(WEB_ORIGIN)%')] private string $webOrigin,
        #[Autowire('%kernel.secret%')] #[\SensitiveParameter] private string $secret,
    ) {
    }

    /** @return array{previewToken: string, registrationIds: non-empty-list<string>, refund: array{status: string, amountMinor?: int}} */
    public function preview(AccountPrincipal $actor, CancellationRequest $request): array
    {
        return $this->withOrder($actor, $request, function (KnownConditions $event, array $order, array $places) use ($actor, $request): array {
            $outcome = $this->calculate($event, $order, $places, $actor, $request, $this->clock->now());
            $refund = ['status' => $outcome['decision']];
            if ($order['owner_id'] === $actor->id && null !== $outcome['amount']) {
                $refund['amountMinor'] = $outcome['amount'];
            }

            return [
                'previewToken' => $this->token($actor, $request, $event, $outcome),
                'registrationIds' => array_column($outcome['active'], 'id'),
                'refund' => $refund,
            ];
        });
    }

    /** @return Accepted */
    public function cancel(
        AccountPrincipal $actor,
        CancellationRequest $request,
        #[\SensitiveParameter] string $key,
        #[\SensitiveParameter] ?string $previewToken = null,
    ): array {
        if (1 !== preg_match('/\A[A-Za-z0-9._~-]{1,128}\z/', $key)) {
            throw new BookingRejected('INVALID_IDEMPOTENCY_KEY');
        }

        return $this->withOrder($actor, $request, function (KnownConditions $event, array $order, array $places) use ($actor, $request, $key, $previewToken): array {
            $digest = $request->digest();
            if (null !== $previewToken) {
                if (1 !== preg_match('/\A[A-Za-z0-9._~-]{1,2048}\z/', $previewToken)) {
                    throw new BookingRejected('CANCELLATION_PREVIEW_STALE');
                }
                $digest = hash('sha256', $digest.':'.$previewToken);
            }
            $cancellationId = $this->claim($actor->id, $key, $digest);
            if (null === $cancellationId) {
                return $this->replay($actor->id, $key, $digest);
            }
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            try {
                $outcome = $this->calculate($event, $order, $places, $actor, $request, $now);
            } catch (BookingRejected $rejection) {
                if (null !== $previewToken) {
                    throw new BookingRejected('CANCELLATION_PREVIEW_STALE');
                }
                throw $rejection;
            }
            if (null !== $previewToken && !hash_equals($this->token($actor, $request, $event, $outcome), $previewToken)) {
                throw new BookingRejected('CANCELLATION_PREVIEW_STALE');
            }

            $id = $request->orderId;
            $decision = $outcome['decision'];
            $instant = $now->format(self::INSTANT);
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO public.booking_cancellation (id, order_id, cancelled_at, refund_decision) VALUES (?, ?, ?, ?)
                SQL, [$cancellationId, $id, $instant, $decision]);
            $released = array_column($outcome['active'], 'id');
            foreach ($released as $registrationId) {
                $this->release($registrationId, $outcome['status'], $event->generation, $instant, $cancellationId);
            }
            $this->db->executeStatement(<<<'SQL'
                UPDATE public.booking_order SET status = 'cancelled', cancelled_at = ? WHERE id = ?
                    AND NOT EXISTS (SELECT 1 FROM public.booking_registration WHERE order_id = ? AND status IN ('held', 'confirmed'))
                SQL, [$instant, $id, $id]);
            if ('processing' === $decision) {
                $this->refunds->reserveCancellation($id, $cancellationId, $released);
            }
            $this->notify($order['owner_id'], $outcome['active'], $cancellationId, $decision);

            return self::acceptance($cancellationId, $id, $instant, $released, $decision);
        });
    }

    /**
     * @template T
     *
     * @param callable(KnownConditions, Order, list<Place>): T $operation
     *
     * @return T
     */
    private function withOrder(AccountPrincipal $actor, CancellationRequest $request, callable $operation): mixed
    {
        try {
            $eventId = $this->db->fetchOne('SELECT event_id FROM public.booking_order WHERE id = ?', [$request->orderId]);
            if (!\is_string($eventId)) {
                throw new BookingRejected('ORDER_NOT_FOUND');
            }

            return $this->conditions->withLocked($eventId, function (KnownConditions $event) use ($actor, $request, $operation): mixed {
                $account = $this->accounts->lockCurrentAccount($actor) ?? throw new BookingRejected('AUTHENTICATION_REQUIRED');
                $order = $this->db->fetchAssociative('SELECT owner_id, status, total_minor FROM public.booking_order WHERE id = ? FOR UPDATE', [$request->orderId]);
                if (false === $order || !\is_string($order['owner_id']) || !\is_string($order['status']) || !\is_int($order['total_minor'])) {
                    throw new BookingRejected('ORDER_NOT_FOUND');
                }
                $places = $this->selectPlaces($request, $order['owner_id'] === $actor->id, $account['emailVerified'] ? $account['emailKey'] : null);

                return $operation($event, ['owner_id' => $order['owner_id'], 'status' => $order['status'], 'total_minor' => $order['total_minor']], $places);
            });
        } catch (UnknownEvent|DriverException) {
            throw new BookingRejected('BOOKING_UNAVAILABLE');
        }
    }

    /**
     * @param Order       $order
     * @param list<Place> $places
     *
     * @return Outcome
     */
    private function calculate(KnownConditions $event, array $order, array $places, AccountPrincipal $actor, CancellationRequest $request, \DateTimeImmutable $now): array
    {
        $held = 'held' === $order['status'];
        if ($held && ($order['owner_id'] !== $actor->id || null !== $request->registrationIds)) {
            throw new BookingRejected('CANCELLATION_UNAVAILABLE_FOR_STATE');
        }
        if ($now >= $event->startsAt) {
            throw new BookingRejected('CANCELLATION_CLOSED');
        }
        $status = $held ? 'held' : 'confirmed';
        $active = array_values(array_filter($places, static fn (array $place): bool => $status === $place['status']));
        if ([] === $active || !\in_array($order['status'], ['held', 'confirmed'], true)
            || (null !== $request->registrationIds && \count($active) !== \count($places))) {
            throw new BookingRejected('CANCELLATION_UNAVAILABLE_FOR_STATE');
        }

        $decision = match (true) {
            $held => $this->refunds->awaitingPaymentResolution($request->orderId) ? 'awaitingPaymentResolution' : 'notApplicable',
            0 === $order['total_minor'] => 'notApplicable',
            self::refundWindowOpen($now, $event->startsAt) => 'processing',
            default => 'notEligible',
        };

        return ['status' => $status, 'active' => $active, 'decision' => $decision,
            'amount' => 'processing' === $decision ? array_sum(array_column($active, 'price')) : null];
    }

    /** @param Outcome $outcome */
    private function token(AccountPrincipal $actor, CancellationRequest $request, KnownConditions $event, array $outcome): string
    {
        return hash_hmac('sha256', json_encode([
            'booking.cancellation-preview.v1', $actor->id, $request->digest(),
            $event->startsAt->setTimezone(new \DateTimeZone('UTC'))->format(self::INSTANT),
            $outcome['status'], array_column($outcome['active'], 'id'), $outcome['decision'], $outcome['amount'],
        ], \JSON_THROW_ON_ERROR), $this->secret);
    }

    public static function refundWindowOpen(\DateTimeImmutable $now, \DateTimeImmutable $startsAt): bool
    {
        $cutoff = $startsAt->setTimezone(new \DateTimeZone('UTC'))->sub(new \DateInterval('PT86400S'));

        return $now <= $cutoff;
    }

    /** @return list<Place> */
    private function selectPlaces(CancellationRequest $request, bool $owner, ?string $verifiedKey): array
    {
        $selected = $request->registrationIds;
        if (!$owner && (null === $verifiedKey || null === $selected || 1 !== \count($selected))) {
            throw new BookingRejected('ORDER_NOT_FOUND');
        }
        $places = [];
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT id, email_key, delivery_email, locale, status, unit_price_minor, confirmed_at IS NOT NULL AS was_confirmed
            FROM public.booking_registration WHERE order_id = ? ORDER BY id FOR UPDATE
            SQL, [$request->orderId]);
        foreach ($rows as $row) {
            if (!\is_string($row['id']) || !\is_string($row['status']) || !\is_string($row['email_key'])
                || !\is_string($row['locale']) || !\is_string($row['delivery_email']) || !\is_int($row['unit_price_minor']) || !\is_bool($row['was_confirmed'])) {
                throw new \UnexpectedValueException('Invalid cancellation registration.');
            }
            if (null !== $selected && !\in_array($row['id'], $selected, true)) {
                continue;
            }
            if (!$owner && ($row['email_key'] !== $verifiedKey || !$row['was_confirmed'])) {
                throw new BookingRejected('ORDER_NOT_FOUND');
            }
            $places[] = ['id' => $row['id'], 'emailKey' => $row['email_key'], 'address' => $row['delivery_email'],
                'locale' => $row['locale'], 'status' => $row['status'], 'price' => $row['unit_price_minor']];
        }
        if (null !== $selected && \count($places) !== \count($selected)) {
            throw new BookingRejected('ORDER_NOT_FOUND');
        }

        return $places;
    }

    private function claim(string $actorId, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $digest): ?string
    {
        try {
            $id = $this->db->fetchOne(<<<'SQL'
                INSERT INTO public.command_receipt (actor_id, operation, idempotency_key, request_digest, result_id, result_status)
                VALUES (?, ?, ?, decode(?, 'hex'), gen_random_uuid(), 200)
                ON CONFLICT (actor_id, operation, idempotency_key) DO NOTHING
                RETURNING result_id
                SQL, [$actorId, self::OPERATION, $key, $digest]);
        } catch (DriverException $error) {
            if ('55P03' === $error->getSQLState()) {
                throw new BookingRejected('COMMAND_IN_PROGRESS');
            }
            throw $error;
        }

        return match (true) {
            false === $id => null,
            \is_string($id) => $id,
            default => throw new \UnexpectedValueException('Invalid cancellation receipt.'),
        };
    }

    /** @return Accepted */
    private function replay(string $actorId, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $digest): array
    {
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT encode(r.request_digest, 'hex') AS digest, c.id, c.order_id, c.cancelled_at, c.refund_decision
            FROM public.command_receipt r JOIN public.booking_cancellation c ON c.id = r.result_id
            WHERE r.actor_id = ? AND r.operation = ? AND r.idempotency_key = ? AND r.result_status = 200
            SQL, [$actorId, self::OPERATION, $key]);
        if (false === $row || !\is_string($row['digest']) || !\is_string($row['id']) || !\is_string($row['order_id'])
            || !\is_string($row['cancelled_at']) || !\is_string($row['refund_decision'])) {
            throw new \UnexpectedValueException('Missing accepted cancellation.');
        }
        if (!hash_equals($row['digest'], $digest)) {
            throw new BookingRejected('IDEMPOTENCY_KEY_REUSED');
        }
        $released = $this->db->fetchFirstColumn('SELECT registration_id FROM public.booking_cancellation_registration WHERE cancellation_id = ? ORDER BY registration_id', [$row['id']]);
        foreach ($released as $id) {
            if (!\is_string($id)) {
                throw new \UnexpectedValueException('Invalid released registration.');
            }
        }
        $instant = (new \DateTimeImmutable($row['cancelled_at']))->setTimezone(new \DateTimeZone('UTC'))->format(self::INSTANT);

        return self::acceptance($row['id'], $row['order_id'], $instant, $released, $row['refund_decision']);
    }

    private function release(string $registrationId, string $status, int $generation, string $instant, string $cancellationId): void
    {
        $changed = $this->db->executeStatement(<<<'SQL'
            WITH released AS (
                UPDATE public.booking_registration SET status = 'cancelled', cancelled_at = ?
                WHERE id = ? AND status = ? RETURNING id
            )
            UPDATE public.booking_registration_period p SET end_generation = ?, ended_at = ?
            FROM released WHERE p.registration_id = released.id AND p.source = ? AND p.end_generation IS NULL
            SQL, [$instant, $registrationId, $status, $generation, $instant, RescheduleIntentReader::SOURCE]);
        if (1 !== $changed) {
            throw new \UnexpectedValueException('Cancellation requires an open period for each place.');
        }
        $this->db->executeStatement('INSERT INTO public.booking_cancellation_registration (registration_id, cancellation_id) VALUES (?, ?)',
            [$registrationId, $cancellationId]);
    }

    /** @param non-empty-list<Place> $places */
    private function notify(string $ownerId, #[\SensitiveParameter] array $places, string $id, string $decision): void
    {
        $owner = $this->accounts->notificationContact($ownerId);
        $recipients = [];
        if (null !== $owner) {
            $recipients[$owner['emailKey']] = $owner;
        }
        $locales = $this->accounts->deliveryLocales(array_column($places, 'emailKey'));
        foreach ($places as $place) {
            $recipients[$place['emailKey']] ??= [
                'address' => $place['address'],
                'locale' => $locales[$place['emailKey']] ?? $place['locale'],
            ];
        }
        foreach ($recipients as $email => $recipient) {
            $ru = 'ru' === $recipient['locale'];
            $subject = $ru ? 'Запись на мероприятие отменена' : 'Event registration cancelled';
            $body = $ru ? "Отмена принята. Место освобождено.\nНомер отмены: $id" : "Cancellation accepted. The place has been released.\nCancellation ID: $id";
            if ($email === ($owner['emailKey'] ?? null)) {
                $body .= match ($decision) {
                    'processing' => $ru ? "\nВозврат обрабатывается." : "\nThe refund is being processed.",
                    'awaitingPaymentResolution' => $ru ? "\nРезультат исходного платежа проверяется." : "\nThe original payment is being checked.",
                    'notEligible' => $ru ? "\nЭта отмена не даёт права на возврат." : "\nThis cancellation is not eligible for a refund.",
                    default => '',
                };
            }
            $link = rtrim($this->webOrigin, '/').'/'.$recipient['locale'];
            $body .= $ru ? "\n\nВойти в EventHub: $link" : "\n\nSign in to EventHub: $link";
            $this->notifications->enqueue(new Notification(
                'booking-cancelled:'.$id, $recipient['address'], 'booking.cancelled', $recipient['locale'], 1, $subject, $body,
            ));
        }
    }

    /** @param list<string> $released
     *
     * @return Accepted
     */
    private static function acceptance(string $id, string $orderId, string $instant, array $released, string $decision): array
    {
        return ['cancellationId' => $id, 'orderId' => $orderId, 'cancelledAt' => $instant,
            'releasedRegistrationIds' => $released, 'refund' => ['status' => $decision]];
    }
}
