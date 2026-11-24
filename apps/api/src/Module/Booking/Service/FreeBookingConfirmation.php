<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Booking\DTO\BookingRequest;
use App\Module\Content\ContentReadProvider;
use App\Module\Content\KnownConditions;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Notification\DTO\Notification;
use App\Module\Notification\Service\NotificationQueue;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class FreeBookingConfirmation
{
    public function __construct(
        private ContentReadProvider $content,
        private AccountAccess $accounts,
        private NotificationQueue $notifications,
        #[Autowire('%env(WEB_ORIGIN)%')] private string $webOrigin,
    ) {
    }

    /** @param array{locale: 'ru'|'en', emailKey: string, deliveryEmail: string, ...} $owner */
    public function enqueue(string $orderId, KnownConditions $event, #[\SensitiveParameter] BookingRequest $request, #[\SensitiveParameter] array $owner, string $bookingLocale): void
    {
        $document = $this->content->event($event->eventId, $event->generation)->document;
        $titles = $document['title'] ?? null;
        if (!\is_array($titles) || !\is_string($titles['ru'] ?? null) || !\is_string($titles['en'] ?? null)) {
            throw new \UnexpectedValueException('Missing localized event title.');
        }
        $locales = $this->accounts->deliveryLocales(array_map(static fn (array $participant): string => $participant['email']->comparisonKey, $request->participants));
        $recipients = [$owner['emailKey'] => ['address' => $owner['deliveryEmail'], 'locale' => $owner['locale']]];
        foreach ($request->participants as $participant) {
            $key = $participant['email']->comparisonKey;
            $recipients[$key] ??= [
                'address' => $participant['email']->deliveryAddress,
                'locale' => $locales[$key] ?? $participant['locale'] ?? $bookingLocale,
            ];
        }
        $start = $event->startsAt->format(\DateTimeInterface::ATOM);
        foreach ($recipients as $key => $recipient) {
            $locale = $recipient['locale'];
            $ownsOrder = $key === $owner['emailKey'];
            $link = rtrim($this->webOrigin, '/').'/'.$locale;
            [$subject, $body] = match ($locale) {
                'ru' => [
                    'Запись на мероприятие подтверждена',
                    ($ownsOrder ? 'Ваш бесплатный заказ подтверждён.' : 'Ваше место подтверждено. Оплата не требуется.')
                    ."\n\nМероприятие: {$titles['ru']}\nНачало: $start\nНомер заказа: $orderId"
                    ."\n\nДля просмотра войдите в EventHub с подтверждённым адресом, на который пришло это письмо: $link",
                ],
                'en' => [
                    'Your event registration is confirmed',
                    ($ownsOrder ? 'Your free order is confirmed.' : 'Your place is confirmed. No payment is needed.')
                    ."\n\nEvent: {$titles['en']}\nStarts: $start\nOrder number: $orderId"
                    ."\n\nTo view your booking, sign in to EventHub with the verified email address that received this message: $link",
                ],
                default => throw new \LogicException('Unsupported booking locale.'),
            };
            $this->notifications->enqueue(new Notification(
                'booking-confirmed:'.$orderId, $recipient['address'], 'booking.confirmed', $locale, 1, $subject, $body,
            ));
        }
    }
}
