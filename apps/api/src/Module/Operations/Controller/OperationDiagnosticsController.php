<?php

declare(strict_types=1);

namespace App\Module\Operations\Controller;

use App\Module\Identity\AccountPrincipal;
use App\Module\Operations\Service\OperationDiagnostics;
use App\Shared\Http\ProblemHttpException;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class OperationDiagnosticsController
{
    public function __construct(private Security $security, private OperationDiagnostics $diagnostics)
    {
    }

    #[Route('/api/admin/operations/{operationId}', name: 'getOperationDiagnostics', defaults: ['_identity_noindex' => true, '_identity_current' => true], methods: ['GET'])]
    public function __invoke(string $operationId): JsonResponse
    {
        $account = $this->security->getUser();
        if (!$account instanceof AccountPrincipal) {
            throw new ProblemHttpException(401, 'AUTHENTICATION_REQUIRED');
        }
        if (!\in_array('ROLE_ADMIN', $account->getRoles(), true)) {
            throw new ProblemHttpException(403, 'ADMIN_REQUIRED');
        }
        if (1 !== preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $operationId)) {
            throw new ProblemHttpException(400, 'INVALID_OPERATION_ID');
        }

        try {
            $operation = $this->diagnostics->read(strtolower($operationId));
        } catch (DriverException) {
            throw new ProblemHttpException(503, 'OPERATION_DIAGNOSTICS_UNAVAILABLE');
        }
        if (null === $operation) {
            throw new ProblemHttpException(404, 'OPERATION_NOT_FOUND');
        }

        return new JsonResponse($operation, 200, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
