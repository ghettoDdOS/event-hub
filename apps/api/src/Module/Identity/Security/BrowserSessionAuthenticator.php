<?php

declare(strict_types=1);

namespace App\Module\Identity\Security;

use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\CanonicalEmail;
use App\Module\Identity\Controller\IdentityInput;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Operations\Service\RequestRateLimits;
use App\Shared\Http\JsonInput;
use App\Shared\Http\ProblemHttpException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class BrowserSessionAuthenticator extends AbstractAuthenticator
{
    private const string NETWORK_LIMIT = 'identity-login-network';
    private const string ADDRESS_LIMIT = 'identity-login-address';

    public function __construct(
        private readonly BrowserAccountSession $sessions,
        private readonly AccountAccess $accounts,
        private readonly RequestRateLimits $limits,
    ) {
    }

    public function supports(Request $request): bool
    {
        return self::login($request)
            || (true === $request->attributes->get('_identity_current') && $request->hasPreviousSession());
    }

    public function authenticate(Request $request): Passport
    {
        $account = self::login($request) ? $this->authenticatePassword($request) : $this->authenticateSession($request);

        return new SelfValidatingPassport(new UserBadge($account->id, static fn (): AccountPrincipal => $account));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        if (self::login($request) && $token->getUser() instanceof AccountPrincipal) {
            $this->sessions->signIn($request, $token->getUser());
        }

        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        if (self::login($request)) {
            throw new ProblemHttpException(401, 'INVALID_CREDENTIALS');
        }

        return null;
    }

    private function authenticateSession(Request $request): AccountPrincipal
    {
        $reference = $this->sessions->readAndRelease($request);
        if (null === $reference) {
            throw new BadCredentialsException();
        }

        return $this->accounts->current($reference['id'], $reference['version']) ?? throw new BadCredentialsException();
    }

    private function authenticatePassword(Request $request): AccountPrincipal
    {
        $this->limits->requireNetwork(self::NETWORK_LIMIT, $request);
        $fields = JsonInput::read($request);
        $email = $fields['email'] ?? null;
        $password = $fields['password'] ?? null;
        $errors = new ConstraintViolationList();
        $address = null;
        if (array_diff_key($fields, ['email' => true, 'password' => true])) {
            IdentityInput::invalid($errors, '_request');
        }
        if (\is_string($email)) {
            try {
                $address = CanonicalEmail::fromInput($email);
            } catch (\InvalidArgumentException) {
                // Validation errors never echo credentials.
            }
        }
        if (null === $address) {
            IdentityInput::invalid($errors, 'email');
        }
        if (!\is_string($password) || 1 !== preg_match('/\A[^\x00]{1,128}\z/u', $password)) {
            IdentityInput::invalid($errors, 'password');
        }
        if (\count($errors) > 0 || null === $address || !\is_string($password)) {
            throw new ValidationFailedException(null, $errors);
        }
        $this->limits->requireSubject(self::ADDRESS_LIMIT, $address->comparisonKey);

        return $this->accounts->authenticate($address, $password) ?? throw new BadCredentialsException();
    }

    private static function login(Request $request): bool
    {
        return 'loginAccount' === $request->attributes->get('_route');
    }
}
