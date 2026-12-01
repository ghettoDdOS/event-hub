<?php

declare(strict_types=1);

namespace App\Module\Identity\Controller;

use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\Security\BrowserAccountSession;
use App\Module\Identity\Service\AccountAccess;
use App\Shared\Http\ProblemHttpException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class IdentitySessionController
{
    private const array HEADERS = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'];

    public function __construct(private Security $security, private BrowserAccountSession $sessions, private AccountAccess $accounts)
    {
    }

    #[Route('/api/identity/session', name: 'getIdentitySession', methods: ['GET'], defaults: ['_identity_noindex' => true, '_identity_current' => true])]
    #[Route('/api/identity/session', name: 'loginAccount', methods: ['POST'], defaults: ['_identity_noindex' => true])]
    public function context(Request $request): JsonResponse
    {
        $account = $this->security->getUser();
        if (!$account instanceof AccountPrincipal) {
            throw new ProblemHttpException(401, 'AUTHENTICATION_REQUIRED');
        }
        $email = $this->accounts->currentDeliveryAddress($account);
        if (null === $email) {
            throw new ProblemHttpException(401, 'AUTHENTICATION_REQUIRED');
        }

        return new JsonResponse([
            'account' => $account->toArray(),
            'email' => $email,
            'csrf' => ['token' => $this->sessions->csrfFor($request, $account)],
        ], headers: self::HEADERS);
    }

    #[Route('/api/identity/session', name: 'logoutAccount', methods: ['DELETE'], defaults: ['_identity_noindex' => true])]
    public function logout(Request $request): Response
    {
        $this->sessions->signOut($request);

        return new Response('', Response::HTTP_NO_CONTENT, self::HEADERS);
    }
}
