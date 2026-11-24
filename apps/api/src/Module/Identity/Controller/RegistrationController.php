<?php

declare(strict_types=1);

namespace App\Module\Identity\Controller;

use App\Module\Identity\CanonicalEmail;
use App\Module\Identity\Service\RegisterParticipant;
use App\Module\Operations\Service\RequestRateLimits;
use App\Shared\Http\JsonInput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

#[AsController]
final readonly class RegistrationController
{
    private const string NETWORK_LIMIT = 'identity-registration-network';
    private const string ADDRESS_LIMIT = 'identity-registration-address';

    public function __construct(
        private RegisterParticipant $register,
        private RequestRateLimits $limits,
    ) {
    }

    #[Route('/api/identity/registrations', name: 'registerAccount', methods: ['POST'], defaults: ['_identity_noindex' => true])]
    public function __invoke(Request $request): Response
    {
        $this->limits->requireNetwork(self::NETWORK_LIMIT, $request);
        $fields = JsonInput::read($request);
        $errors = new ConstraintViolationList();
        $name = $fields['name'] ?? null;
        $email = $fields['email'] ?? null;
        $password = $fields['password'] ?? null;
        $locale = $fields['locale'] ?? null;
        $address = null;

        if (array_diff_key($fields, array_flip(['name', 'email', 'password', 'locale']))) {
            IdentityInput::invalid($errors, '_request');
        }
        if (!\is_string($name) || 1 !== preg_match('/\A[^\p{Cc}]{1,128}\z/u', $name) || 1 === preg_match('/\A[\p{Z}\s]*\z/u', $name)) {
            IdentityInput::invalid($errors, 'name');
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
        if (!\is_string($password) || !IdentityInput::isNewPassword($password)) {
            IdentityInput::invalid($errors, 'password');
        }
        if ('ru' !== $locale && 'en' !== $locale) {
            IdentityInput::invalid($errors, 'locale');
        }
        if (\count($errors) > 0 || !\is_string($name) || null === $address || !\is_string($password) || !\is_string($locale)) {
            throw new ValidationFailedException(null, $errors);
        }

        $this->limits->requireSubject(self::ADDRESS_LIMIT, $address->comparisonKey);
        $this->register->register($name, $address, $password, $locale);

        return new Response('', Response::HTTP_ACCEPTED, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
