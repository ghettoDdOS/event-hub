<?php

declare(strict_types=1);

namespace App\Module\Identity\Controller;

use App\Module\Identity\AccountProofPurpose;
use App\Module\Identity\Service\ConsumeAccountProof;
use App\Module\Operations\Service\RequestRateLimits;
use App\Shared\Http\JsonInput;
use App\Shared\Http\ProblemHttpException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

#[AsController]
final readonly class AccountProofController
{
    public function __construct(
        private ConsumeAccountProof $proofs,
        private RequestRateLimits $limits,
    ) {
    }

    #[Route('/api/identity/email-verifications', name: 'verifyAccountEmail', methods: ['POST'], defaults: ['_identity_noindex' => true])]
    public function verify(Request $request): Response
    {
        return $this->consume($request, AccountProofPurpose::VerifyEmail, 'identity-verify-network');
    }

    #[Route('/api/identity/password-resets', name: 'resetAccountPassword', methods: ['POST'], defaults: ['_identity_noindex' => true])]
    public function reset(Request $request): Response
    {
        return $this->consume($request, AccountProofPurpose::ResetPassword, 'identity-reset-network');
    }

    private function consume(Request $request, AccountProofPurpose $purpose, string $profile): Response
    {
        $this->limits->requireNetwork($profile, $request);
        $fields = JsonInput::read($request);
        $proof = $fields['proof'] ?? null;
        $password = $fields['password'] ?? null;
        $errors = new ConstraintViolationList();
        if (array_diff_key($fields, ['proof' => true, 'password' => true])) {
            IdentityInput::invalid($errors, '_request');
        }
        if (!\is_string($proof) || 1 !== preg_match('/\A[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]\z/', $proof)) {
            IdentityInput::invalid($errors, 'proof');
        }
        if (!\is_string($password) || !IdentityInput::isNewPassword($password)) {
            IdentityInput::invalid($errors, 'password');
        }
        if (\count($errors) > 0 || !\is_string($proof) || !\is_string($password)) {
            throw new ValidationFailedException(null, $errors);
        }
        if (!$this->proofs->changePassword($purpose, $proof, $password)) {
            throw new ProblemHttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'INVALID_PROOF');
        }

        return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
