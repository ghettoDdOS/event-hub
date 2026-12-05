<?php

declare(strict_types=1);

namespace App\Module\Booking\Controller;

use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\Service\ParticipantCsvExportDownload;
use App\Module\Booking\Service\ParticipantCsvExportRequest;
use App\Module\Identity\AccountPrincipal;
use App\Shared\Http\JsonInput;
use App\Shared\Http\ProblemHttpException;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ParticipantCsvExportController
{
    private const array PRIVATE = ['_identity_noindex' => true, '_identity_current' => true];

    public function __construct(
        private Security $security,
        private ParticipantCsvExportRequest $exports,
        private ParticipantCsvExportDownload $downloads,
    ) {
    }

    #[Route('/api/events/{eventId}/participants/exports', name: 'createParticipantCsvExport', defaults: self::PRIVATE, methods: ['POST'])]
    public function create(Request $request, string $eventId): Response
    {
        return $this->respond(function (AccountPrincipal $actor) use ($request, $eventId): array {
            $keys = $request->headers->all('Idempotency-Key');
            if (1 !== \count($keys) || !\is_string($keys[0] ?? null)) {
                throw new ProblemHttpException(Response::HTTP_BAD_REQUEST, 'INVALID_IDEMPOTENCY_KEY');
            }

            return $this->exports->create($actor, $eventId, JsonInput::read($request), $keys[0], $request->attributes->getString('requestId'));
        }, Response::HTTP_ACCEPTED);
    }

    #[Route('/api/events/{eventId}/participants/exports/{exportId}', name: 'getParticipantCsvExport', defaults: self::PRIVATE, methods: ['GET'])]
    public function state(string $eventId, string $exportId): Response
    {
        return $this->respond(fn (AccountPrincipal $actor): array => $this->exports->state($actor, $eventId, $exportId), Response::HTTP_OK);
    }

    #[Route('/api/events/{eventId}/participants/exports/{exportId}/download', name: 'downloadParticipantCsvExport', defaults: self::PRIVATE, methods: ['GET'])]
    public function download(Request $request, string $eventId, string $exportId): Response
    {
        return $this->respond(function (AccountPrincipal $actor) use ($request, $eventId, $exportId): Response {
            $stream = $this->downloads->open($actor, $eventId, $exportId, $request->attributes->getString('requestId'));

            return new StreamedResponse(static function () use ($stream): void {
                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            }, Response::HTTP_OK, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="participants.csv"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }, Response::HTTP_OK);
    }

    /** @param \Closure(AccountPrincipal): (array<string, mixed>|Response) $action */
    private function respond(\Closure $action, int $responseStatus): Response
    {
        $actor = $this->security->getUser();
        if (!$actor instanceof AccountPrincipal) {
            throw new ProblemHttpException(Response::HTTP_UNAUTHORIZED, 'AUTHENTICATION_REQUIRED');
        }
        try {
            $result = $action($actor);
        } catch (BookingRejected $rejected) {
            $code = $rejected->getMessage();
            $status = match ($code) {
                'INVALID_EVENT_ID', 'INVALID_EXPORT_ID', 'INVALID_IDEMPOTENCY_KEY' => 400,
                'AUTHENTICATION_REQUIRED' => 401,
                'ORGANIZATIONAL_ACCESS_REQUIRED' => 403,
                'EVENT_NOT_FOUND', 'EXPORT_NOT_FOUND' => 404,
                'IDEMPOTENCY_KEY_REUSED', 'COMMAND_IN_PROGRESS', 'EXPORT_NOT_READY' => 409,
                'EXPORT_EXPIRED' => 410,
                'VALIDATION_FAILED' => 422,
                'CMS_ASSIGNMENT_UNAVAILABLE', 'EXPORT_FILE_UNAVAILABLE' => 503,
                default => throw $rejected,
            };
            throw new ProblemHttpException($status, $code, null === $rejected->field ? [] : ['errors' => (object) [$rejected->field => ['Invalid value.']]]);
        } catch (DriverException) {
            throw new ProblemHttpException(Response::HTTP_SERVICE_UNAVAILABLE, 'BOOKING_UNAVAILABLE');
        }

        $response = $result instanceof Response ? $result : new JsonResponse($result, $responseStatus);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
