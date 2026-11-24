<?php

declare(strict_types=1);

namespace App\Module\Operations\Controller;

use App\Module\Identity\AccountPrincipal;
use App\Module\Operations\Service\RetryOperation;
use App\Module\Operations\Service\RetryRejected;
use App\Shared\Http\ProblemHttpException;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class RetryOperationController
{
    public function __construct(private Security $security, private RetryOperation $retry)
    {
    }

    #[Route('/api/admin/operations/{operationId}/retry', name: 'retryOriginalOperation', defaults: ['_identity_noindex' => true, '_identity_current' => true], methods: ['POST'])]
    public function __invoke(Request $request, string $operationId): JsonResponse
    {
        $account = $this->security->getUser();
        if (!$account instanceof AccountPrincipal) {
            throw new ProblemHttpException(401, 'AUTHENTICATION_REQUIRED');
        }
        $keys = $request->headers->all('Idempotency-Key');
        if (1 !== \count($keys) || null === $keys[0]) {
            throw new ProblemHttpException(400, 'INVALID_IDEMPOTENCY_KEY');
        }
        if ('' !== $request->getContent()) {
            throw new ProblemHttpException(400, 'UNEXPECTED_BODY');
        }

        try {
            $result = $this->retry->accept($account, $operationId, $keys[0], $request->attributes->getString('requestId'));
        } catch (RetryRejected $rejected) {
            $code = $rejected->getMessage();
            $status = match ($code) {
                'INVALID_OPERATION_ID', 'INVALID_IDEMPOTENCY_KEY' => 400,
                'ADMIN_REQUIRED' => 403,
                'OPERATION_NOT_FOUND' => 404,
                'OPERATION_NOT_RETRYABLE', 'IDEMPOTENCY_KEY_REUSED' => 409,
                default => throw $rejected,
            };
            throw new ProblemHttpException($status, $code);
        } catch (DriverException) {
            throw new ProblemHttpException(503, 'OPERATION_RETRY_UNAVAILABLE');
        }

        return new JsonResponse($result, 202, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
