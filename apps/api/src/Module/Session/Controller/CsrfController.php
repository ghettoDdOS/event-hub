<?php

declare(strict_types=1);

namespace App\Module\Session\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[AsController]
final class CsrfController
{
    #[Route('/api/csrf', name: 'getCsrfContext', methods: ['GET'])]
    public function __invoke(CsrfTokenManagerInterface $tokens): JsonResponse
    {
        $token = $tokens->getToken('browser')->getValue();

        return new JsonResponse(['token' => $token], headers: ['Cache-Control' => 'no-store']);
    }
}
