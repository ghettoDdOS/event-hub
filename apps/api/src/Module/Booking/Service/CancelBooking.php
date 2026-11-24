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
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-type Accepted array{cancellationId: string, orderId: string, cancelledAt: string, releasedRegistrationIds: list<string>, refund: array{status: string}}
 * @phpstan-type Place array{id: string, emailKey: string, address: string, locale: string, status: string}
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
        #[Autowire('%env(WEB_ORIGIN)%')] private string $webOrigin,
    ) {
    }

    /** @return Accepted */
    public function cancel(AccountPrincipal $actor, CancellationRequest $request, #[\SensitiveParameter] string $key): array
    {
        if (1 !== preg_match('/\A[A-Za-z0-9._~-]{1,128}\z/', $key)) {
            throw new BookingRejected('INVALID_IDEMPOTENCY_KEY');
        }
        try {
            $eventId = $this->db->fetchOne('SELECT event_id FROM public.booking_order WHERE id = ?', [$request->orderId]);
            if (!\is_string($eventId)) {
                throw new BookingRejected('ORDER_NOT_FOUND');
            }

            return $this->conditions->withLocked($eventId, function (KnownConditions $event) use ($actor, $request, $key): array {
                $account = $this->accounts->lockCurrentAccount($actor) ?? throw new BookingRejected('AUTHENTICATION_REQUIRED');
                $id = $request->orderId;
                $order = $this->db->fetchAssociative('SELECT owner_id, status, total_minor FROM public.booking_order WHERE id = ? FOR UPDATE', [$id]);
                if (false === $order || !\is_string($order['owner_id']) || !\is_int($order['total_minor'])) {
                    throw new BookingRejected('ORDER_NOT_FOUND');
                }
                $owner = $order['owner_id'] === $actor->id;
                $places = $this->selectPlaces($request, $owner, $account['emailVerified'] ? $account['emailKey'] : null);
                $digest = $request->digest();
                $cancellationId = $this->claim($actor->id, $key, $digest);
                if (null === $cancellationId) {
                    return $this->replay($actor->id, $key, $digest);
                }

                $held = 'held' === $order['status'];
                if ($held && (!$owner || null !== $request->registrationIds)) {
                    throw new BookingRejected('CANCELLATION_UNAVAILABLE_FOR_STATE');
                }
                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                if ($now >= $event->startsAt) {
                    throw new BookingRejected('CANCELLATION_CLOSED');
                }
                $status = $held ? 'held' : 'confirmed';
                $active = array_values(array_filter($places, static fn (array $place): bool => $status === $place['status']));
                if ([] === $active || (!\in_array($order['status'], ['held', 'confirmed'], true))
                    || (null !== $request->registrationIds && \count($active) !== \count($places))) {
                    throw new BookingRejected('CANCELLATION_UNAVAILABLE_FOR_STATE');
                }

                $decision = match (true) {
                    $held => $this->refunds->awaitingPaymentResolution($id) ? 'awaitingPaymentResolution' : 'notApplicable',
                    0 === $order['total_minor'] => 'notApplicable',
                    self::refundWindowOpen($now, $event->startsAt) => 'processing',
                    default => 'notEligible',
                };
                $instant = $now->format(self::INSTANT);
                $this->db->executeStatement(<<<'SQL'
                    INSERT INTO public.booking_cancellation (id, order_id, cancelled_at, refund_decision) VALUES (?, ?, ?, ?)
                    SQL, [$cancellationId, $id, $instant, $decision]);
                $released = array_column($active, 'id');
                foreach ($released as $registrationId) {
                    $this->release($registrationId, $status, $event->generation, $instant, $cancellationId);
                }
                $this->db->executeStatement(<<<'SQL'
                    UPDATE public.booking_order SET status = 'cancelled', cancelled_at = ? WHERE id = ?
                        AND NOT EXISTS (SELECT 1 FROM public.booking_registration WHERE order_id = ? AND status IN ('held', 'confirmed'))
                    SQL, [$instant, $id, $id]);
                if ('processing' === $decision) {
                    $this->refunds->reserveCancellation($id, $cancellationId, $released);
                }
                $this->notify($order['owner_id'], $active, $cancellationId, $decision);

                return self::acceptance($cancellationId, $id, $instant, $released, $decision);
            });
        } catch (UnknownEvent|DriverException) {
            throw new BookingRejected('BOOKING_UNAVAILABLE');
        }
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
            SELECT id, email_key, delivery_email, locale, status, confirmed_at IS NOT NULL AS was_confirmed
            FROM public.booking_registration WHERE order_id = ? ORDER BY id FOR UPDATE
            SQL, [$request->orderId]);
        foreach ($rows as $row) {
            if (!\is_string($row['id']) || !\is_string($row['status']) || !\is_string($row['email_key'])
                || !\is_string($row['locale']) || !\is_string($row['delivery_email']) || !\is_bool($row['was_confirmed'])) {
                throw new \UnexpectedValueException('Invalid cancellation registration.');
            }
            if (null !== $selected && !\in_array($row['id'], $selected, true)) {
                continue;
            }
            if (!$owner && ($row['email_key'] !== $verifiedKey || !$row['was_confirmed'])) {
                throw new BookingRejected('ORDER_NOT_FOUND');
            }
            $places[] = ['id' => $row['id'], 'emailKey' => $row['email_key'], 'address' => $row['delivery_email'],
                'locale' => $row['locale'], 'status' => $row['status']];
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
