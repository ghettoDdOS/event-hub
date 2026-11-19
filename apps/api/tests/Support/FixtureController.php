<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsController]
final class FixtureController
{
    #[Route('/_test/error', methods: ['GET'])]
    public function error(): never
    {
        throw new \RuntimeException('postgresql://user:fixture-secret@db/private?token=fixture-token');
    }

    #[Route('/_test/validation', methods: ['GET'])]
    public function validation(ValidatorInterface $validator): never
    {
        $violations = $validator->validate('', new Assert\NotBlank());

        throw new ValidationFailedException('', $violations);
    }

    #[Route('/_test/session', methods: ['GET'])]
    public function session(Request $request): JsonResponse
    {
        return new JsonResponse(['value' => $request->getSession()->get('fixture_value', 0)]);
    }

    #[Route('/_test/session', methods: ['POST'])]
    public function mutate(Request $request): JsonResponse
    {
        $session = $request->getSession();
        $session->set('fixture_value', $session->get('fixture_value', 0) + 1);
        $session->save();

        return new JsonResponse(['updated' => true]);
    }

    #[Route('/_test/session/slow', methods: ['POST'])]
    public function slow(Request $request, HttpClientInterface $http): JsonResponse
    {
        $session = $request->getSession();
        $session->set('inflight', true);
        $session->save();
        $http->request('GET', $request->query->getString('upstream'), ['timeout' => 5, 'max_duration' => 6])->getContent();

        return new JsonResponse(['updated' => true]);
    }
}
