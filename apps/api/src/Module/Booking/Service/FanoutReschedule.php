<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use App\Module\Background\Repository\Outbox;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Notification\DTO\Notification;
use App\Module\Notification\Service\NotificationQueue;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-type Recipient array{emailKey: string, address: string, locale: string}
 * @phpstan-type Place array{periodId: int, ownerId: string, recipient: Recipient}
 */
final readonly class FanoutReschedule
{
    public const string QUEUE = 'jobs';
    private const string TYPE = 'booking.reschedule';
    private const int PAGE_SIZE = 50;

    public function __construct(
        private Connection $db,
        private Delivery $delivery,
        private AccountAccess $accounts,
        private NotificationQueue $notifications,
        private Outbox $outbox,
        #[Autowire('%env(WEB_ORIGIN)%')] private string $webOrigin,
    ) {
    }

    /** @return array<string, \Closure(BackgroundMessage, DeliveryClaim): ?DeliveryError> */
    public function handlers(): array
    {
        return [self::TYPE.':1' => $this->handle(...)];
    }

    public function handle(BackgroundMessage $message, DeliveryClaim $claim): ?DeliveryError
    {
        if ($this->db->isTransactionActive()) {
            throw new \LogicException('Reschedule fanout requires an independent delivery transaction.');
        }
        if (self::QUEUE !== $claim->consumer || $claim->intentId !== $message->intentId
            || self::TYPE !== $message->type || 1 !== $message->schemaVersion) {
            return DeliveryError::Permanent;
        }
        try {
            return $this->db->transactional(function () use ($message, $claim): ?DeliveryError {
                $this->db->executeStatement("SET LOCAL lock_timeout = '1s'");
                $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");
                if (!$this->delivery->lockCurrentClaim($claim)) {
                    return null;
                }
                $row = $this->db->fetchAssociative(<<<'SQL'
                    SELECT r.source, r.generation, r.event_id, r.previous_start, r.new_start, r.fanout_after_id, r.fanout_completed_at
                    FROM public.booking_reschedule_receipt r JOIN public.background_outbox o ON o.reference_id = r.id
                    WHERE r.id = ? AND o.id = ? AND o.message_type = ? AND o.schema_version = 1
                    FOR UPDATE OF r
                    SQL, [$message->referenceId, $message->intentId, self::TYPE]);
                if (false === $row || !\is_string($row['source']) || !\is_int($row['generation']) || !\is_string($row['event_id'])
                    || !\is_string($row['previous_start']) || !\is_string($row['new_start']) || !\is_int($row['fanout_after_id'])) {
                    return DeliveryError::Permanent;
                }
                $this->delivery->complete($claim, function () use ($row, $message): void {
                    if (null !== $row['fanout_completed_at']) {
                        return;
                    }
                    $this->fanout($message->referenceId, $row['event_id'], $row['source'], $row['generation'], $row['fanout_after_id'],
                        new \DateTimeImmutable($row['previous_start']), new \DateTimeImmutable($row['new_start']));
                });

                return null;
            });
        } catch (DriverException) {
            return DeliveryError::Retryable;
        }
    }

    private function fanout(string $receipt, string $event, string $source, int $generation, int $cursor, \DateTimeImmutable $previous, \DateTimeImmutable $next): void
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT p.id, b.owner_id, r.email_key, r.delivery_email, r.locale
            FROM public.booking_registration_period p
            JOIN public.booking_registration r ON r.id = p.registration_id
            JOIN public.booking_order b ON b.id = r.order_id
            WHERE p.event_id = ? AND p.source = ? AND p.id > ?
                AND p.start_generation < ? AND (p.end_generation IS NULL OR p.end_generation >= ?)
            ORDER BY p.id LIMIT ?
            SQL, [$event, $source, $cursor, $generation, $generation, self::PAGE_SIZE + 1],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER]);
        $places = [];
        foreach (\array_slice($rows, 0, self::PAGE_SIZE) as $row) {
            if (!\is_int($row['id']) || !\is_string($row['owner_id']) || !\is_string($row['email_key'])
                || !\is_string($row['delivery_email']) || !\is_string($row['locale'])) {
                throw new \UnexpectedValueException('Invalid reschedule recipient record.');
            }
            $places[] = ['periodId' => $row['id'], 'ownerId' => $row['owner_id'], 'recipient' => [
                'emailKey' => $row['email_key'], 'address' => $row['delivery_email'], 'locale' => $row['locale'],
            ]];
        }
        $cursor = $this->notifyPage($places, $receipt, $previous, $next) ?? $cursor;
        if (\count($rows) > self::PAGE_SIZE) {
            $this->db->executeStatement('UPDATE public.booking_reschedule_receipt SET fanout_after_id = ? WHERE id = ?', [$cursor, $receipt]);
            $this->outbox->append(sprintf('booking-reschedule-page:%s:%d', $receipt, $cursor), self::TYPE, 1, $receipt);

            return;
        }
        $this->db->executeStatement(<<<'SQL'
            UPDATE public.booking_reschedule_receipt SET fanout_after_id = ?, fanout_completed_at = clock_timestamp()
            WHERE id = ?
            SQL, [$cursor, $receipt]);
    }

    /** @param list<Place> $places */
    private function notifyPage(#[\SensitiveParameter] array $places, string $receipt, \DateTimeImmutable $previous, \DateTimeImmutable $next): ?int
    {
        $keys = array_column(array_column($places, 'recipient'), 'emailKey');
        $accountLocales = [];
        foreach (array_chunk(array_values(array_unique($keys)), 3) as $chunk) {
            $accountLocales += $this->accounts->deliveryLocales($chunk);
        }
        $authors = [];
        $last = null;
        foreach ($places as $place) {
            $ownerId = $place['ownerId'];
            if (!\array_key_exists($ownerId, $authors)) {
                $authors[$ownerId] = $this->accounts->notificationContact($ownerId);
                if (null !== $authors[$ownerId]) {
                    $this->notify($receipt, $authors[$ownerId], $previous, $next);
                }
            }
            $attendee = $place['recipient'];
            $attendee['locale'] = $accountLocales[$attendee['emailKey']] ?? $attendee['locale'];
            $this->notify($receipt, $attendee, $previous, $next);
            $last = $place['periodId'];
        }

        return $last;
    }

    /** @param Recipient $recipient */
    private function notify(string $receipt, #[\SensitiveParameter] array $recipient, \DateTimeImmutable $previous, \DateTimeImmutable $next): void
    {
        $saved = $this->db->executeStatement(<<<'SQL'
            INSERT INTO public.booking_reschedule_recipient (receipt_id, recipient_digest)
            VALUES (?, decode(?, 'hex')) ON CONFLICT DO NOTHING
            SQL, [$receipt, hash('sha256', $recipient['emailKey'])]);
        if (0 === $saved) {
            return;
        }
        $from = $previous->format(\DateTimeInterface::ATOM);
        $to = $next->format(\DateTimeInterface::ATOM);
        $locale = $recipient['locale'];
        $link = rtrim($this->webOrigin, '/').'/'.$locale;
        $ru = 'ru' === $locale;
        $subject = $ru ? 'Время мероприятия изменилось' : 'Event start time changed';
        $body = $ru ? "Прежнее начало: $from\nНовое начало: $to\n\nВойти в EventHub: $link"
            : "Previous start: $from\nNew start: $to\n\nSign in to EventHub: $link";
        $this->notifications->enqueue(new Notification('booking-rescheduled:'.$receipt, $recipient['address'], 'booking.rescheduled', $locale, 1, $subject, $body));
    }
}
