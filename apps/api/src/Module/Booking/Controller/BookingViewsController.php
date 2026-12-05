<?php

declare(strict_types=1);

namespace App\Module\Booking\Controller;

use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\Service\BookingViews;
use App\Module\Identity\AccountPrincipal;
use App\Shared\Http\ProblemHttpException;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class BookingViewsController
{
    private const array PRIVATE_READ = ['_identity_noindex' => true, '_identity_current' => true];

    public function __construct(private Security $security, private BookingViews $views)
    {
    }

    #[Route('/api/me/orders', name: 'listOwnOrders', defaults: self::PRIVATE_READ, methods: ['GET'])]
    public function orders(Request $request): JsonResponse
    {
        return $this->respond(fn (AccountPrincipal $actor): array => $this->views->orders($actor, ...self::pagination($request)));
    }

    #[Route('/api/me/registrations', name: 'listOwnRegistrations', defaults: self::PRIVATE_READ, methods: ['GET'])]
    public function registrations(Request $request): JsonResponse
    {
        return $this->respond(function (AccountPrincipal $actor) use ($request): array {
            $include = $request->query->all()['includeVenueTimeZone'] ?? 'false';
            if ('true' !== $include && 'false' !== $include) {
                throw new BookingRejected('INVALID_PAGE');
            }
            [$limit, $cursor] = self::pagination($request);

            return $this->views->registrations($actor, $limit, $cursor, 'true' === $include);
        });
    }

    #[Route('/api/workspace/events', name: 'listWorkspaceEvents', defaults: self::PRIVATE_READ, methods: ['GET'])]
    public function workspaceEvents(Request $request): JsonResponse
    {
        return $this->respond(function (AccountPrincipal $actor) use ($request): array {
            $locale = $request->query->all()['locale'] ?? null;
            if ('ru' !== $locale && 'en' !== $locale) {
                throw new BookingRejected('INVALID_LOCALE');
            }

            return $this->views->workspaceEvents($actor, $locale, ...self::pagination($request));
        });
    }

    #[Route('/api/events/{eventId}/participants', name: 'listEventParticipants', defaults: self::PRIVATE_READ, methods: ['GET'])]
    public function participants(Request $request, string $eventId): JsonResponse
    {
        return $this->respond(function (AccountPrincipal $actor) use ($request, $eventId): array {
            $status = $request->query->all()['status'] ?? null;
            if (null !== $status && !\in_array($status, ['held', 'confirmed', 'expired', 'cancelled'], true)) {
                throw new BookingRejected('INVALID_REGISTRATION_STATUS');
            }

            return $this->views->eventParticipants($actor, $eventId, $status, ...self::pagination($request));
        });
    }

    #[Route('/api/orders/{orderId}', name: 'getBookingOrder', defaults: self::PRIVATE_READ, methods: ['GET'])]
    public function order(string $orderId): JsonResponse
    {
        return $this->respond(fn (AccountPrincipal $actor): array => $this->views->order($actor, $orderId));
    }

    #[Route('/api/orders/{orderId}/payment', name: 'getOrderPayment', defaults: self::PRIVATE_READ, methods: ['GET'])]
    public function payment(string $orderId): JsonResponse
    {
        return $this->respond(fn (AccountPrincipal $actor): array => $this->views->payment($actor, $orderId));
    }

    /** @param \Closure(AccountPrincipal): array<string, mixed> $read */
    private function respond(\Closure $read): JsonResponse
    {
        $account = $this->security->getUser();
        if (!$account instanceof AccountPrincipal) {
            throw new ProblemHttpException(401, 'AUTHENTICATION_REQUIRED');
        }
        try {
            $value = $read($account);
        } catch (BookingRejected $rejected) {
            $code = $rejected->getMessage();
            $status = match ($code) {
                'INVALID_PAGE', 'INVALID_CURSOR', 'INVALID_ORDER_ID', 'INVALID_EVENT_ID', 'INVALID_REGISTRATION_STATUS', 'INVALID_LOCALE' => 400,
                'AUTHENTICATION_REQUIRED' => 401,
                'ORGANIZATIONAL_ACCESS_REQUIRED' => 403,
                'ORDER_NOT_FOUND', 'EVENT_NOT_FOUND' => 404,
                'BOOKING_UNAVAILABLE', 'CMS_ASSIGNMENT_UNAVAILABLE' => 503,
                default => throw $rejected,
            };
            throw new ProblemHttpException($status, $code);
        } catch (DriverException) {
            throw new ProblemHttpException(503, 'BOOKING_UNAVAILABLE');
        }

        return new JsonResponse($value, headers: ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }

    /** @return array{int, ?string} */
    private static function pagination(Request $request): array
    {
        $query = $request->query->all();
        $size = $query['pageSize'] ?? '50';
        $cursor = $query['cursor'] ?? null;
        if (!\is_string($size) || 1 !== preg_match('/\A(?:[1-9][0-9]?|100)\z/', $size)) {
            throw new BookingRejected('INVALID_PAGE');
        }
        if (null !== $cursor && (!\is_string($cursor) || 1 !== preg_match('/\A[A-Za-z0-9._~-]{1,2048}\z/', $cursor))) {
            throw new BookingRejected('INVALID_CURSOR');
        }

        return [(int) $size, $cursor];
    }
}
