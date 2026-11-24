<?php

declare(strict_types=1);

namespace App\Module\Booking\Controller;

use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\DTO\CancellationRequest;
use App\Module\Booking\Service\CancelBooking;
use App\Module\Identity\AccountPrincipal;
use App\Shared\Http\JsonInput;
use App\Shared\Http\ProblemHttpException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class CancelBookingOrderController
{
    public function __construct(private Security $security, private CancelBooking $booking)
    {
    }

    #[Route('/api/orders/{orderId}/cancellations', name: 'cancelBookingOrder', defaults: ['_identity_noindex' => true, '_identity_current' => true], methods: ['POST'])]
    public function __invoke(Request $request, string $orderId): JsonResponse
    {
        $account = $this->security->getUser();
        if (!$account instanceof AccountPrincipal) {
            throw new ProblemHttpException(401, 'AUTHENTICATION_REQUIRED');
        }
        $keys = $request->headers->all('Idempotency-Key');
        if (1 !== \count($keys) || null === $keys[0]) {
            throw new ProblemHttpException(400, 'INVALID_IDEMPOTENCY_KEY');
        }
        try {
            $accepted = $this->booking->cancel($account, CancellationRequest::fromInput($orderId, JsonInput::read($request)), $keys[0]);
        } catch (BookingRejected $rejection) {
            $code = $rejection->getMessage();
            $status = match ($code) {
                'INVALID_ORDER_ID', 'INVALID_IDEMPOTENCY_KEY' => 400,
                'AUTHENTICATION_REQUIRED' => 401,
                'ORDER_NOT_FOUND' => 404,
                'CANCELLATION_CLOSED', 'CANCELLATION_UNAVAILABLE_FOR_STATE', 'IDEMPOTENCY_KEY_REUSED', 'COMMAND_IN_PROGRESS' => 409,
                'VALIDATION_FAILED' => 422,
                'BOOKING_UNAVAILABLE' => 503,
                default => throw $rejection,
            };
            $extensions = null === $rejection->field ? [] : ['errors' => (object) [$rejection->field => ['Invalid value.']]];
            throw new ProblemHttpException($status, $code, $extensions);
        }

        return new JsonResponse($accepted, headers: ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
