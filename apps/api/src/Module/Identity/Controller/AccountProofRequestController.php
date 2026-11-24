<?php

declare(strict_types=1);

namespace App\Module\Identity\Controller;

use App\Module\Identity\AccountProofPurpose;
use App\Module\Identity\CanonicalEmail;
use App\Module\Identity\Service\AccountProofMail;
use App\Module\Operations\Service\RequestRateLimits;
use App\Shared\Http\JsonInput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

#[AsController]
final readonly class AccountProofRequestController
{
    public function __construct(
        private AccountProofMail $mail,
        private RequestRateLimits $limits,
    ) {
    }

    #[Route('/api/identity/email-verification-requests', name: 'requestAccountEmailVerification', methods: ['POST'], defaults: ['_identity_noindex' => true])]
    public function resend(Request $request): Response
    {
        return $this->requestMail($request, AccountProofPurpose::VerifyEmail, 'identity-resend');
    }

    #[Route('/api/identity/password-recovery-requests', name: 'requestPasswordRecovery', methods: ['POST'], defaults: ['_identity_noindex' => true])]
    public function recover(Request $request): Response
    {
        return $this->requestMail($request, AccountProofPurpose::ResetPassword, 'identity-recovery');
    }

    private function requestMail(Request $request, AccountProofPurpose $purpose, string $profile): Response
    {
        $this->limits->requireNetwork($profile.'-network', $request);
        $fields = JsonInput::read($request);
        $email = $fields['email'] ?? null;
        $locale = $fields['locale'] ?? null;
        $errors = new ConstraintViolationList();
        $address = null;
        if (array_diff_key($fields, ['email' => true, 'locale' => true])) {
            IdentityInput::invalid($errors, '_request');
        }
        if (\is_string($email)) {
            try {
                $address = CanonicalEmail::fromInput($email);
            } catch (\InvalidArgumentException) {
                // The shared validation response does not echo address data.
            }
        }
        if (null === $address) {
            IdentityInput::invalid($errors, 'email');
        }
        if ('ru' !== $locale && 'en' !== $locale) {
            IdentityInput::invalid($errors, 'locale');
        }
        if (\count($errors) > 0 || null === $address || !\is_string($locale)) {
            throw new ValidationFailedException(null, $errors);
        }
        if ($this->limits->allowSubject($profile.'-address', $address->comparisonKey)) {
            $this->mail->request($purpose, $address, $locale);
        }

        return new Response('', Response::HTTP_ACCEPTED, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
