<?php

declare(strict_types=1);

namespace App\Module\Identity\Security;

use App\Module\Identity\AccountPrincipal;
use App\Shared\Http\ProblemHttpException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final readonly class BrowserAccountSession
{
    private const string ACCOUNT = '_eventhub_identity';

    public function __construct(private CsrfTokenManagerInterface $tokens)
    {
    }

    /** @return array{id: string, version: int}|null */
    public function readAndRelease(Request $request): ?array
    {
        $session = $request->getSession();
        $reference = $session->get(self::ACCOUNT);
        $session->save();
        if (!\is_array($reference) || !\is_string($reference['id'] ?? null)
            || 1 !== preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $reference['id'])
            || !\is_int($reference['version'] ?? null) || $reference['version'] < 1) {
            return null;
        }

        return ['id' => $reference['id'], 'version' => $reference['version']];
    }

    public function signIn(Request $request, AccountPrincipal $account): void
    {
        $session = $this->rotate($request);
        $session->set(self::ACCOUNT, self::reference($account));
    }

    public function csrfFor(Request $request, AccountPrincipal $account): string
    {
        if ($request->getSession()->get(self::ACCOUNT) !== self::reference($account)) {
            throw new ProblemHttpException(401, 'AUTHENTICATION_REQUIRED');
        }

        return $this->tokens->getToken('browser')->getValue();
    }

    public function signOut(Request $request): void
    {
        $this->rotate($request);
    }

    private function rotate(Request $request): SessionInterface
    {
        $session = $request->getSession();
        // A concurrent logout/login can replace the session after the first CSRF check.
        $token = $request->headers->get('X-CSRF-Token', '');
        if ('' === $token || !$this->tokens->isTokenValid(new CsrfToken('browser', $token))) {
            throw new AccessDeniedHttpException();
        }
        if (!$session->invalidate()) {
            throw new \RuntimeException('Browser session rotation failed.');
        }

        return $session;
    }

    /** @return array{id: string, version: int} */
    private static function reference(AccountPrincipal $account): array
    {
        return ['id' => $account->id, 'version' => $account->credentialVersion];
    }
}
