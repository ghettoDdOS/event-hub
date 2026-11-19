<?php

declare(strict_types=1);

namespace App\Module\Operations\Controller;

use App\Module\Operations\Service\Readiness;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class HealthController
{
    #[Route('/health/live', name: 'getLiveness', methods: ['GET'])]
    public function live(): Response
    {
        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/health/ready', name: 'getReadiness', methods: ['GET'])]
    public function ready(Readiness $readiness): JsonResponse
    {
        if (!$readiness->isReady()) {
            throw new ServiceUnavailableHttpException();
        }

        return new JsonResponse(['status' => 'ready']);
    }
}
