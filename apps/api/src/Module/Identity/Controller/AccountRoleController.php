<?php

declare(strict_types=1);

namespace App\Module\Identity\Controller;

use App\Module\Identity\AccountId;
use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\ManagedRole;
use App\Module\Identity\RoleChangeResult;
use App\Module\Identity\Service\AccountPermissions;
use App\Shared\Http\ProblemHttpException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class AccountRoleController
{
    private const string PATH = '/api/identity/accounts/{accountId}/roles/{role}';
    private const array REQUIREMENTS = ['accountId' => AccountId::PATTERN, 'role' => 'admin|organizer'];
    private const array DEFAULTS = ['_identity_noindex' => true, '_identity_current' => true];

    public function __construct(private Security $security, private AccountPermissions $permissions)
    {
    }

    #[Route(self::PATH, name: 'grantAccountRole', requirements: self::REQUIREMENTS, defaults: self::DEFAULTS, methods: ['PUT'])]
    public function grant(Request $request, string $accountId, string $role): Response
    {
        return $this->change($request, $accountId, ManagedRole::from($role), true);
    }

    #[Route(self::PATH, name: 'revokeAccountRole', requirements: self::REQUIREMENTS, defaults: self::DEFAULTS, methods: ['DELETE'])]
    public function revoke(Request $request, string $accountId, string $role): Response
    {
        return $this->change($request, $accountId, ManagedRole::from($role), false);
    }

    private function change(Request $request, string $accountId, ManagedRole $role, bool $grant): Response
    {
        $actor = $this->security->getUser();
        if (!$actor instanceof AccountPrincipal) {
            throw new ProblemHttpException(Response::HTTP_UNAUTHORIZED, 'AUTHENTICATION_REQUIRED');
        }
        if (!\in_array('ROLE_ADMIN', $actor->getRoles(), true)) {
            throw new AccessDeniedHttpException();
        }
        $body = $request->getContent(true);
        try {
            if ('' !== fread($body, 1)) {
                throw new BadRequestHttpException();
            }
        } finally {
            fclose($body);
        }

        return match ($this->permissions->changeRole($actor, strtolower($accountId), $role, $grant, $request->attributes->getString('requestId'))) {
            RoleChangeResult::Accepted => new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']),
            RoleChangeResult::Forbidden => throw new AccessDeniedHttpException(),
            RoleChangeResult::MissingAccount => throw new ProblemHttpException(Response::HTTP_NOT_FOUND, 'ACCOUNT_NOT_FOUND'),
            RoleChangeResult::IneligibleAccount => throw new ProblemHttpException(Response::HTTP_CONFLICT, 'ACCOUNT_NOT_ELIGIBLE'),
        };
    }
}
