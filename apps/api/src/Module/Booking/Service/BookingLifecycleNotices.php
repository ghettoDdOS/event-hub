<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Identity\Service\AccountAccess;
use App\Module\Notification\DTO\Notification;
use App\Module\Notification\Service\NotificationQueue;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class BookingLifecycleNotices
{
    public function __construct(
        private Connection $db,
        private AccountAccess $accounts,
        private NotificationQueue $notifications,
        #[Autowire('%env(WEB_ORIGIN)%')] private string $webOrigin,
    ) {
    }

    public function expired(string $orderId): void
    {
        $this->group($orderId, false);
    }

    public function confirmed(string $orderId): void
    {
        $this->group($orderId, true);
    }

    /** @param 'capacity'|'duplicate'|'start'|'cancelled' $reason */
    public function compensation(string $orderId, string $reason): void
    {
        $owner = $this->owner($orderId);
        if (null === $owner) {
            return;
        }
        $ru = 'ru' === $owner['locale'];
        [$subject, $why] = match ($reason) {
            'capacity' => $ru
                ? ['Место уже занято — деньги вернутся', 'Свободных мест для всей группы уже нет.']
                : ['Your places are no longer available; a refund is underway', 'There are no longer enough places for the whole group.'],
            'duplicate' => $ru
                ? ['Бронь не восстановлена, возврат обрабатывается', 'У одного из участников уже есть действующая запись на это мероприятие.']
                : ['Booking not reinstated; a refund is underway', 'One of the attendees already has an active registration for this event.'],
            'start' => $ru
                ? ['Бронь не восстановлена, возврат обрабатывается', 'К моменту подтверждения оплаты мероприятие уже началось.']
                : ['Booking not reinstated; a refund is underway', 'The event had already started when payment was confirmed.'],
            'cancelled' => $ru
                ? ['Оплата отменённой брони, возврат обрабатывается', 'Бронь была отменена до подтверждения оплаты.']
                : ['Cancelled booking paid; a refund is underway', 'The booking was cancelled before payment was confirmed.'],
        };
        $body = $why.($ru ? "\nБронь не восстановлена. Полный возврат обрабатывается." : "\nThe booking has not been reinstated. A full refund is being processed.");
        $this->enqueue('booking-late-unavailable:'.$orderId, 'booking.late_unavailable', $owner['address'], $owner['locale'], $subject, $body, $orderId);
    }

    public function refundSucceeded(string $orderId, string $operationId): void
    {
        $owner = $this->owner($orderId);
        if (null === $owner) {
            return;
        }
        $ru = 'ru' === $owner['locale'];
        $this->enqueue('booking-refunded:'.$operationId, 'booking.refunded', $owner['address'], $owner['locale'],
            $ru ? 'Возврат выполнен' : 'Your refund is complete',
            $ru ? 'Платёжный сервис подтвердил возврат по вашему заказу.' : 'The payment provider has confirmed the refund on your order.',
            $orderId);
    }

    private function group(string $orderId, bool $confirmed): void
    {
        $owner = $this->owner($orderId);
        $people = $this->db->fetchAllAssociative('SELECT email_key, delivery_email, locale FROM public.booking_registration WHERE order_id = ? ORDER BY id', [$orderId]);
        $recipients = [];
        if (null !== $owner) {
            $recipients[$owner['emailKey']] = $owner;
        }
        $emails = [];
        foreach ($people as $person) {
            if (!\is_string($person['email_key']) || !\is_string($person['delivery_email']) || !\is_string($person['locale'])) {
                throw new \UnexpectedValueException('Invalid booking notification recipient.');
            }
            $emails[] = $person['email_key'];
            $recipients[$person['email_key']] ??= ['address' => $person['delivery_email'], 'locale' => $person['locale']];
        }
        $locales = [] === $emails ? [] : $this->accounts->deliveryLocales($emails);
        foreach ($recipients as $key => $recipient) {
            $locale = $key === ($owner['emailKey'] ?? null) ? $recipient['locale'] : ($locales[$key] ?? $recipient['locale']);
            $ru = 'ru' === $locale;
            if ($confirmed) {
                $this->enqueue('booking-paid:'.$orderId, 'booking.paid', $recipient['address'], $locale,
                    $ru ? 'Оплата подтверждена, места закреплены' : 'Payment confirmed; places secured',
                    $ru ? 'Оплата подтверждена. Все места заказа закреплены.' : 'Payment is confirmed. All places in the order are secured.',
                    $orderId);
            } else {
                $this->enqueue('booking-expired:'.$orderId, 'booking.expired', $recipient['address'], $locale,
                    $ru ? 'Срок бронирования истёк' : 'The booking hold expired',
                    $ru ? 'Срок бронирования истёк, места освобождены. Не оплачивайте бронь по старой ссылке.'
                        : 'The booking hold expired and the places were released. Do not pay using the old link.',
                    $orderId);
            }
        }
    }

    /** @return array{emailKey: string, address: string, locale: 'ru'|'en'}|null */
    private function owner(string $orderId): ?array
    {
        $ownerId = $this->db->fetchOne('SELECT owner_id FROM public.booking_order WHERE id = ?', [$orderId]);
        if (!\is_string($ownerId)) {
            throw new \UnexpectedValueException('Missing booking notification owner.');
        }

        return $this->accounts->notificationContact($ownerId);
    }

    private function enqueue(string $cause, string $kind, #[\SensitiveParameter] string $recipient, string $locale, string $subject, string $body, string $orderId): void
    {
        $link = rtrim($this->webOrigin, '/').'/'.$locale;
        $body .= 'ru' === $locale ? "\n\nЗаказ: $orderId\nВойти в EventHub: $link" : "\n\nOrder: $orderId\nSign in to EventHub: $link";
        $this->notifications->enqueue(new Notification($cause, $recipient, $kind, $locale, 1, $subject, $body));
    }
}
