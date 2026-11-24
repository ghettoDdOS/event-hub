<?php

declare(strict_types=1);

namespace App\Module\Booking\Controller;

use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\Service\CreateBooking;
use App\Module\Identity\AccountPrincipal;
use App\Module\Operations\Service\RequestRateLimits;
use App\Shared\Http\JsonInput;
use App\Shared\Http\ProblemHttpException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class CreateBookingOrderController
{
    public function __construct(
        private Security $security,
        private CreateBooking $booking,
        private RequestRateLimits $limits,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/api/orders', name: 'createBookingOrder', defaults: ['_identity_noindex' => true, '_identity_current' => true], methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $account = $this->security->getUser();
        if (!$account instanceof AccountPrincipal) {
            throw new ProblemHttpException(Response::HTTP_UNAUTHORIZED, 'AUTHENTICATION_REQUIRED');
        }
        $keys = $request->headers->all('Idempotency-Key');
        if (1 !== \count($keys) || null === $keys[0]) {
            throw new ProblemHttpException(Response::HTTP_BAD_REQUEST, 'INVALID_IDEMPOTENCY_KEY');
        }
        $input = JsonInput::read($request);
        if (\is_array($input['participants'] ?? null)) {
            $input['participants'] = array_map(
                static fn (mixed $value): ?array => $value instanceof \stdClass ? get_object_vars($value) : null,
                $input['participants'],
            );
        }
        try {
            if (!$this->booking->isAcceptedReplay($account, $input, $keys[0])) {
                $this->limits->requireSubject('booking-account', $account->id);
                $this->limits->requireNetwork('booking-network', $request);
            }
            $accepted = $this->booking->place($account, $input, $keys[0]);
        } catch (BookingRejected $rejected) {
            $code = $rejected->getMessage();
            $status = match ($code) {
                'INVALID_IDEMPOTENCY_KEY' => Response::HTTP_BAD_REQUEST,
                'AUTHENTICATION_REQUIRED' => Response::HTTP_UNAUTHORIZED,
                'EMAIL_VERIFICATION_REQUIRED' => Response::HTTP_FORBIDDEN,
                'EVENT_NOT_FOUND' => Response::HTTP_NOT_FOUND,
                'BOOKING_CLOSED', 'INSUFFICIENT_CAPACITY', 'ATTENDEE_ALREADY_REGISTERED',
                'IDEMPOTENCY_KEY_REUSED', 'COMMAND_IN_PROGRESS', 'PRICE_CHANGED' => Response::HTTP_CONFLICT,
                'VALIDATION_FAILED', 'ORDER_TOTAL_TOO_HIGH' => Response::HTTP_UNPROCESSABLE_ENTITY,
                'BOOKING_UNAVAILABLE' => Response::HTTP_SERVICE_UNAVAILABLE,
                default => throw $rejected,
            };
            $extensions = match (true) {
                null !== $rejected->field => ['errors' => (object) [$rejected->field => ['Invalid value.']]],
                null !== $rejected->currentPrice => ['currentPrice' => $rejected->currentPrice],
                default => [],
            };
            throw new ProblemHttpException($status, $code, $extensions);
        }

        $this->logger->notice('booking_accepted', ['orderId' => $accepted['orderId']]);

        return new JsonResponse($accepted, Response::HTTP_CREATED, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
