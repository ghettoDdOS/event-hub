<?php

declare(strict_types=1);

namespace App\Module\Payment\Controller;

use App\Module\Payment\GatewayNotification;
use App\Module\Payment\Service\GatewayInbox;
use App\Shared\Http\JsonInput;
use App\Shared\Http\ProblemHttpException;
use Doctrine\DBAL\Exception;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class GatewayNotificationController
{
    public function __construct(
        private GatewayInbox $inbox,
        #[\SensitiveParameter]
        #[Autowire('%env(default:payment.missing_webhook_secret:PAYMENT_WEBHOOK_SECRET)%')]
        private string $secret,
    ) {
    }

    #[Route('/webhooks/gateway', name: 'receiveGatewayNotification', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $body = JsonInput::readRaw($request);
        if ('' === $this->secret) {
            throw new ProblemHttpException(Response::HTTP_SERVICE_UNAVAILABLE, 'GATEWAY_INBOX_UNAVAILABLE');
        }
        $signatures = $request->headers->all('X-Gateway-Signature');
        if (1 !== \count($signatures) || !\is_string($signatures[0])
            || !hash_equals('sha256='.hash_hmac('sha256', $body, $this->secret), $signatures[0])) {
            throw new ProblemHttpException(Response::HTTP_FORBIDDEN, 'INVALID_GATEWAY_SIGNATURE');
        }
        $ids = $request->headers->all('X-Gateway-Event-Id');
        if (1 !== \count($ids) || !\is_string($ids[0]) || !GatewayNotification::validId($ids[0])) {
            throw new ProblemHttpException(Response::HTTP_BAD_REQUEST, 'INVALID_GATEWAY_EVENT_ID');
        }
        $notification = JsonInput::decodeObject($body);
        if ($ids[0] !== ($notification->id ?? null)) {
            throw new ProblemHttpException(Response::HTTP_BAD_REQUEST, 'INVALID_GATEWAY_EVENT_ID');
        }
        $eventType = GatewayNotification::eventType($notification);
        if (null === $eventType) {
            throw new ProblemHttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'INVALID_GATEWAY_EVENT');
        }
        try {
            $accepted = $this->inbox->accept($ids[0], $eventType, $body);
        } catch (Exception) {
            throw new ProblemHttpException(Response::HTTP_SERVICE_UNAVAILABLE, 'GATEWAY_INBOX_UNAVAILABLE');
        }
        if (!$accepted) {
            throw new ProblemHttpException(Response::HTTP_CONFLICT, 'GATEWAY_EVENT_COLLISION');
        }

        return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
    }
}
