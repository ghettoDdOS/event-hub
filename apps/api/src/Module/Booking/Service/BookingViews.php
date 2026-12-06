<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Integration\Cms\CurrentOrganizerAssignments;
use App\Module\Booking\DTO\BookingRejected;
use App\Module\Content\ContentReadProvider;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\UnknownEvent;
use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Payment\Service\PaymentRead;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-type Row array<string, mixed>
 * @phpstan-type Page array{items: list<Row>, nextCursor: ?string}
 */
final readonly class BookingViews
{
    private const string ID = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';
    private const string INSTANT = 'Y-m-d\TH:i:s.u\Z';

    public function __construct(
        private Connection $db,
        private AccountAccess $accounts,
        private ContentReadProvider $content,
        private EventConditionsProvider $conditions,
        private CurrentOrganizerAssignments $assignments,
        private PaymentRead $payments,
        #[Autowire('%kernel.secret%')] #[\SensitiveParameter] private string $secret,
    ) {
    }

    /** @return Page */
    public function orders(AccountPrincipal $actor, int $limit, #[\SensitiveParameter] ?string $cursor): array
    {
        return $this->read(function (\DateTimeImmutable $now) use ($actor, $limit, $cursor): array {
            $this->identity($actor);
            $scope = "orders\0".$actor->id."\0".$limit;
            $rows = $this->pageRows('SELECT o.* FROM public.booking_order o WHERE o.owner_id = ?', [$actor->id], $limit, $scope, $cursor);
            $payable = [];
            foreach (array_slice($rows, 0, $limit) as $order) {
                if (null !== $order['hold_expires_at']) {
                    $payable[self::text($order, 'id')] = self::payable($order, $now);
                }
            }
            $payments = $this->payments->orders($payable);
            $items = [];
            foreach (array_slice($rows, 0, $limit) as $order) {
                $id = self::text($order, 'id');
                $item = [
                    'orderId' => $id,
                    'eventId' => self::text($order, 'event_id'),
                    'status' => self::text($order, 'status'),
                    'createdAt' => self::instant(self::text($order, 'created_at')),
                    'price' => self::price($order),
                    'paymentStatus' => null === $order['hold_expires_at'] ? 'notRequired' : ($payments[$id]['status'] ?? 'unavailable'),
                    'refundProcessing' => $payments[$id]['refundProcessing'] ?? false,
                ];
                if (null !== $order['hold_expires_at']) {
                    $item['holdExpiresAt'] = self::instant(self::text($order, 'hold_expires_at'));
                }
                $items[] = $item;
            }

            return ['items' => $items, 'nextCursor' => $this->nextCursor($rows, $limit, $scope)];
        });
    }

    /** @return Page */
    public function registrations(AccountPrincipal $actor, int $limit, #[\SensitiveParameter] ?string $cursor, bool $includeVenueTimeZone = false): array
    {
        return $this->read(function (\DateTimeImmutable $now) use ($actor, $limit, $cursor, $includeVenueTimeZone): array {
            $email = $this->identity($actor);
            $scope = "registrations\0".$actor->id."\0".$limit."\0".$email;
            $rows = $this->pageRows(<<<'SQL'
                SELECT o.id, o.order_id, o.event_id, o.status, o.created_at, b.event_starts_at
                FROM public.booking_registration o JOIN public.booking_order b ON b.id=o.order_id WHERE o.email_key = ?
                SQL, [$email], $limit, $scope, $cursor);
            $page = array_slice($rows, 0, $limit);
            $events = array_values(array_unique(array_map(static fn (array $row): string => self::text($row, 'event_id'), $page)));
            $starts = [];
            $venues = [];
            $zones = [];
            if ([] !== $events) {
                $accepted = $this->content->batch('event', $events);
                foreach ($accepted->documents as $document) {
                    $starts[$document['id']] = self::text($document, 'startsAt');
                    if ($includeVenueTimeZone) {
                        $venues[$document['id']] = self::text($document, 'venueId');
                    }
                }
                if ([] !== $venues) {
                    foreach ($this->content->batch('venue', array_values(array_unique($venues)), $accepted->generation)->documents as $venue) {
                        $zones[$venue['id']] = self::text($venue, 'timeZone');
                    }
                }
            }
            $refunds = $this->payments->refunds(array_map(static fn (array $row): string => self::text($row, 'id'), $page));
            $items = [];
            foreach ($page as $place) {
                $id = self::text($place, 'id');
                $event = self::text($place, 'event_id');
                $status = self::text($place, 'status');
                $item = [
                    'registrationId' => $id,
                    'orderId' => self::text($place, 'order_id'),
                    'eventId' => $event,
                    'status' => $status,
                    'createdAt' => self::instant(self::text($place, 'created_at')),
                    'eventStartsAt' => self::instant($starts[$event] ?? self::text($place, 'event_starts_at')),
                    'allowedActions' => 'confirmed' === $status && self::beforeStart($starts[$event] ?? null, $now) ? ['cancelRegistration'] : [],
                    'refundStatus' => $refunds[$id] ?? 'none',
                ];
                if ($includeVenueTimeZone) {
                    $item['eventTimeZone'] = $zones[$venues[$event] ?? ''] ?? null;
                }
                $items[] = $item;
            }

            return ['items' => $items, 'nextCursor' => $this->nextCursor($rows, $limit, $scope)];
        });
    }

    /**
     * @param 'ru'|'en' $locale
     *
     * @return Page
     */
    public function workspaceEvents(AccountPrincipal $actor, string $locale, int $limit, #[\SensitiveParameter] ?string $cursor): array
    {
        $current = $this->accounts->current($actor->id, $actor->credentialVersion)
            ?? throw new BookingRejected('AUTHENTICATION_REQUIRED');
        $roles = $current->getRoles();
        $admin = \in_array('ROLE_ADMIN', $roles, true);
        if (!$admin && !\in_array('ROLE_ORGANIZER', $roles, true)) {
            throw new BookingRejected('ORGANIZATIONAL_ACCESS_REQUIRED');
        }
        $scope = "workspace-events\0".$current->id."\0".($admin ? 'admin' : 'organizer')."\0".$locale."\0".$limit;
        $after = null;
        if (null !== $cursor) {
            if (1 !== preg_match('/\A('.self::ID.')\.([0-9a-f]{64})\z/', $cursor, $parts)
                || !hash_equals($this->signature($scope, $parts[1]), $parts[2])) {
                throw new BookingRejected('INVALID_CURSOR');
            }
            $after = $parts[1];
        }
        try {
            if ($admin) {
                $page = $this->content->workspaceEvents($limit, $after);
                $next = $page->nextAfter;
            } else {
                // One live CMS page per request. A missing accepted document never falls back to a snapshot assignment.
                $assigned = $this->assignments->events($current->id, $limit, $after)
                    ?? throw new BookingRejected('CMS_ASSIGNMENT_UNAVAILABLE');
                $page = $this->content->batch('event', $assigned['eventIds']);
                $next = $assigned['nextCursor'];
            }
            $items = array_map(static function (array $event) use ($locale): array {
                $title = $event['title'] ?? null;
                $localizedTitle = \is_array($title) ? ($title[$locale] ?? null) : null;
                $status = self::text($event, 'status');
                if (!\is_string($localizedTitle) || !\in_array($status, ['published', 'hidden', 'archived'], true)) {
                    throw new \UnexpectedValueException('Invalid workspace event metadata.');
                }

                return ['eventId' => $event['id'], 'title' => $localizedTitle,
                    'startsAt' => self::instant(self::text($event, 'startsAt')), 'status' => $status];
            }, $page->documents);
        } catch (\DateMalformedStringException|\JsonException|\UnexpectedValueException) {
            throw new BookingRejected('BOOKING_UNAVAILABLE');
        }

        return ['items' => $items, 'nextCursor' => null === $next ? null : $next.'.'.$this->signature($scope, $next)];
    }

    /** @return array{eventId: string, capacity: int, occupied: int, overCapacity: bool, items: list<Row>, nextCursor: ?string} */
    public function eventParticipants(AccountPrincipal $actor, string $eventId, ?string $status, int $limit, #[\SensitiveParameter] ?string $cursor): array
    {
        return $this->read(function () use ($actor, $eventId, $status, $limit, $cursor): array {
            $current = $this->accounts->current($actor->id, $actor->credentialVersion)
                ?? throw new BookingRejected('AUTHENTICATION_REQUIRED');
            $roles = $current->getRoles();
            $admin = \in_array('ROLE_ADMIN', $roles, true);
            if (!$admin && !\in_array('ROLE_ORGANIZER', $roles, true)) {
                throw new BookingRejected('ORGANIZATIONAL_ACCESS_REQUIRED');
            }
            if (1 !== preg_match('/\A'.self::ID.'\z/', $eventId)) {
                throw new BookingRejected('INVALID_EVENT_ID');
            }
            if (!$admin) {
                $assigned = $this->assignments->includes($eventId, $current->id);
                if (true !== $assigned) {
                    throw new BookingRejected(null === $assigned ? 'CMS_ASSIGNMENT_UNAVAILABLE' : 'ORGANIZATIONAL_ACCESS_REQUIRED');
                }
            }

            $scope = "event-participants\0".$actor->id."\0".$eventId."\0".$limit."\0".$status;
            $sql = 'SELECT o.id, o.display_name, o.delivery_email, o.created_at, o.status FROM public.booking_registration o WHERE o.event_id = ?';
            $rows = $this->pageRows($sql.(null === $status ? '' : ' AND o.status = ?'),
                null === $status ? [$eventId] : [$eventId, $status], $limit, $scope, $cursor);
            try {
                $capacity = $this->conditions->known($eventId)->capacity;
            } catch (UnknownEvent) {
                throw new BookingRejected('EVENT_NOT_FOUND');
            }
            $occupied = $this->db->fetchOne(<<<'SQL'
                SELECT count(*) FROM public.booking_registration WHERE event_id = ? AND status IN ('held', 'confirmed')
                SQL, [$eventId]);
            if (!\is_int($occupied)) {
                throw new \UnexpectedValueException('Invalid occupied seat count.');
            }

            return [
                'eventId' => $eventId,
                'capacity' => $capacity,
                'occupied' => $occupied,
                'overCapacity' => $occupied > $capacity,
                'items' => array_map(static fn (array $row): array => [
                    'registrationId' => self::text($row, 'id'),
                    'name' => self::text($row, 'display_name'),
                    'email' => self::text($row, 'delivery_email'),
                    'createdAt' => self::instant(self::text($row, 'created_at')),
                    'status' => self::text($row, 'status'),
                ], array_slice($rows, 0, $limit)),
                'nextCursor' => $this->nextCursor($rows, $limit, $scope),
            ];
        });
    }

    /** @return Row */
    public function order(AccountPrincipal $actor, string $id): array
    {
        return $this->read(function (\DateTimeImmutable $now) use ($actor, $id): array {
            $order = $this->owned($actor, $id);
            $event = self::text($order, 'event_id');
            $status = self::text($order, 'status');
            $start = $this->starts([$event])[$event] ?? null;
            $cancellable = self::beforeStart($start, $now) && \in_array($status, ['held', 'confirmed'], true);
            $places = $this->db->fetchAllAssociative(<<<'SQL'
                SELECT id, display_name, delivery_email, status FROM public.booking_registration WHERE order_id = ? ORDER BY id
                SQL, [$id]);
            $state = ['status' => $status];
            if (\in_array($status, ['held', 'expired'], true)) {
                $state['holdExpiresAt'] = self::instant(self::text($order, 'hold_expires_at'));
            }

            return [
                'orderId' => $id,
                'eventId' => $event,
                'createdAt' => self::instant(self::text($order, 'created_at')),
                'serverNow' => $now->format(self::INSTANT),
                'state' => $state,
                'price' => self::price($order),
                'eventStartsAt' => self::instant($start ?? self::text($order, 'event_starts_at')),
                'allowedActions' => $cancellable ? ['cancelOrder'] : [],
                'participants' => array_map(static fn (array $place): array => [
                    'registrationId' => self::text($place, 'id'),
                    'name' => self::text($place, 'display_name'),
                    'email' => self::text($place, 'delivery_email'),
                    'allowedActions' => $cancellable && 'confirmed' === $place['status'] ? ['cancelRegistration'] : [],
                ], $places),
            ];
        });
    }

    /** @return Row */
    public function payment(AccountPrincipal $actor, string $id): array
    {
        return $this->read(function (\DateTimeImmutable $now) use ($actor, $id): array {
            $order = $this->owned($actor, $id);
            if (null === $order['hold_expires_at']) {
                throw new BookingRejected('ORDER_NOT_FOUND');
            }
            $payment = $this->payments->orders([$id => self::payable($order, $now)])[$id] ?? throw new BookingRejected('BOOKING_UNAVAILABLE');
            unset($payment['refundProcessing']);

            return [
                'orderId' => $id,
                'serverNow' => $now->format(self::INSTANT),
                'holdExpiresAt' => self::instant(self::text($order, 'hold_expires_at')),
                'state' => $payment,
            ];
        });
    }

    /**
     * @template T
     *
     * @param \Closure(\DateTimeImmutable): T $projection
     *
     * @return T
     */
    private function read(\Closure $projection): mixed
    {
        return $this->db->transactional(function () use ($projection): mixed {
            $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");

            return $projection(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        });
    }

    private function identity(AccountPrincipal $actor): ?string
    {
        $identity = $this->accounts->currentEmailIdentity($actor) ?? throw new BookingRejected('AUTHENTICATION_REQUIRED');

        return $identity['verifiedEmailKey'];
    }

    /** @return Row */
    private function owned(AccountPrincipal $actor, string $id): array
    {
        $this->identity($actor);
        if (1 !== preg_match('/\A'.self::ID.'\z/', $id)) {
            throw new BookingRejected('INVALID_ORDER_ID');
        }
        $row = $this->db->fetchAssociative('SELECT * FROM public.booking_order WHERE id=? AND owner_id=?', [$id, $actor->id]);

        return false === $row ? throw new BookingRejected('ORDER_NOT_FOUND') : $row;
    }

    /**
     * @param list<?string> $params
     *
     * @return list<Row>
     */
    private function pageRows(string $sql, #[\SensitiveParameter] array $params, int $limit, #[\SensitiveParameter] string $scope, #[\SensitiveParameter] ?string $cursor): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new BookingRejected('INVALID_PAGE');
        }
        if (null !== $cursor) {
            $parts = explode('.', $cursor, 2);
            [$encoded, $signature] = $parts + ['', ''];
            if (\strlen($cursor) > 200 || !hash_equals($this->signature($scope, $encoded), $signature)
                || false === ($position = base64_decode(strtr($encoded, '-_', '+/'), true))
                || 1 !== preg_match('/\A([^|]+)\|('.self::ID.')\z/', $position, $matches)) {
                throw new BookingRejected('INVALID_CURSOR');
            }
            $sql .= ' AND (o.created_at, o.id) < (CAST(? AS timestamptz), CAST(? AS uuid))';
            $params[] = $matches[1];
            $params[] = $matches[2];
        }
        $sql .= ' ORDER BY o.created_at DESC, o.id DESC LIMIT ?';

        return $this->db->fetchAllAssociative($sql, [...$params, $limit + 1], [\count($params) => ParameterType::INTEGER]);
    }

    /** @param list<Row> $rows */
    private function nextCursor(array $rows, int $limit, #[\SensitiveParameter] string $scope): ?string
    {
        if (\count($rows) <= $limit) {
            return null;
        }
        $edge = $rows[$limit - 1];
        $encoded = rtrim(strtr(base64_encode(self::instant(self::text($edge, 'created_at')).'|'.self::text($edge, 'id')), '+/', '-_'), '=');

        return $encoded.'.'.$this->signature($scope, $encoded);
    }

    private function signature(#[\SensitiveParameter] string $scope, string $position): string
    {
        return hash_hmac('sha256', "booking-workspace:v1\0".$scope."\0".$position, $this->secret);
    }

    /**
     * @param list<string> $events
     *
     * @return array<string, string>
     */
    private function starts(array $events): array
    {
        if ([] === $events) {
            return [];
        }
        $starts = [];
        foreach ($this->content->batch('event', array_values(array_unique($events)))->documents as $document) {
            $starts[$document['id']] = self::text($document, 'startsAt');
        }

        return $starts;
    }

    private static function beforeStart(?string $start, \DateTimeImmutable $now): bool
    {
        return null !== $start && $now < new \DateTimeImmutable($start);
    }

    /** @param Row $order */
    private static function payable(array $order, \DateTimeImmutable $now): bool
    {
        return 'held' === $order['status'] && self::beforeStart(self::text($order, 'hold_expires_at'), $now);
    }

    /**
     * @param Row $row
     *
     * @return array{unitPriceMinor: int, totalMinor: int, currency: 'RUB'}
     */
    private static function price(array $row): array
    {
        if (!\is_int($row['unit_price_minor']) || !\is_int($row['total_minor'])) {
            throw new \UnexpectedValueException('Invalid original booking price.');
        }

        return ['unitPriceMinor' => $row['unit_price_minor'], 'totalMinor' => $row['total_minor'], 'currency' => 'RUB'];
    }

    private static function instant(string $value): string
    {
        return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format(self::INSTANT);
    }

    /** @param Row $row */
    private static function text(array $row, string $field): string
    {
        $value = $row[$field] ?? null;

        return \is_string($value) ? $value : throw new \UnexpectedValueException('Invalid booking projection.');
    }
}
