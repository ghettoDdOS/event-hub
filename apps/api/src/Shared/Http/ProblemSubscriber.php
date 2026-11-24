<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final readonly class ProblemSubscriber implements EventSubscriberInterface
{
    public function __construct(private SerializerInterface $serializer, private LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Handle before Symfony's default exception logger can record raw exception text.
        return [KernelEvents::EXCEPTION => ['onException', 64]];
    }

    public function onException(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        $validation = $error instanceof ValidationFailedException ? $error : $error->getPrevious();
        $status = $validation instanceof ValidationFailedException ? 422 : ($error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500);
        $status = $status >= 400 && $status <= 599 ? $status : 500;
        $code = $error instanceof ProblemHttpException ? $error->publicCode : match ($status) {
            400 => 'bad_request',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            422 => 'validation_failed',
            429 => 'RATE_LIMITED',
            503 => 'not_ready',
            default => $status >= 500 ? 'internal_error' : 'request_failed',
        };
        $requestId = $event->getRequest()->attributes->getString('requestId');
        $problem = [
            'type' => 'about:blank',
            'title' => Response::$statusTexts[$status] ?? 'Request Failed',
            'status' => $status,
            'code' => $code,
            'requestId' => $requestId,
        ];
        if ($validation instanceof ValidationFailedException) {
            $errors = [];
            foreach ($validation->getViolations() as $violation) {
                $field = $violation->getPropertyPath() ?: '_request';
                $errors[$field][] = NotBlank::IS_BLANK_ERROR === $violation->getCode()
                    ? 'This value should not be blank.'
                    : 'Invalid value.';
            }
            $problem['errors'] = (object) $errors;
        }
        if ($error instanceof ProblemHttpException) {
            $problem += $error->publicExtensions;
        }
        $headers = ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store'];
        if (true === $event->getRequest()->attributes->get('_identity_noindex')) {
            $headers['X-Robots-Tag'] = 'noindex';
        }
        if ($error instanceof HttpExceptionInterface) {
            $headers += array_intersect_key($error->getHeaders(), ['Allow' => true, 'Retry-After' => true]);
            if (401 === $status && 'Bearer' === ($error->getHeaders()['WWW-Authenticate'] ?? null)) {
                $headers['WWW-Authenticate'] = 'Bearer';
            }
        }
        $this->logger->warning('api_request_failed', ['requestId' => $requestId, 'status' => $status, 'code' => $code]);
        $event->setResponse(JsonResponse::fromJsonString($this->serializer->serialize($problem, 'json'), $status, $headers));
    }
}
