<?php

declare(strict_types=1);

namespace App\Module\Identity\Controller;

use App\Module\Identity\InvalidOrganizerCursor;
use App\Module\Identity\OrganizerDirectory;
use App\Module\Identity\OrganizerDirectoryUnavailable;
use App\Shared\Http\ProblemHttpException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final readonly class CmsOrganizerDirectoryController
{
    public function __construct(
        private OrganizerDirectory $directory,
        #[Autowire('%env(default::CMS_ORGANIZER_DIRECTORY_KEY)%')] #[\SensitiveParameter] private ?string $key,
        #[Autowire('%env(default::CMS_ORGANIZER_DIRECTORY_PREVIOUS_KEY)%')] #[\SensitiveParameter] private ?string $previousKey,
        #[Autowire('%env(default::CMS_READ_KEY)%')] #[\SensitiveParameter] private ?string $contentKey,
    ) {
    }

    #[Route('/internal/cms/v1/organizers', name: 'searchCmsOrganizers', methods: ['GET'], stateless: true)]
    public function search(Request $request): JsonResponse
    {
        $this->authorize($request);
        $params = self::parameters($request, ['query', 'pageSize', 'cursor']);
        $query = $params['query'] ?? throw self::invalidRequest();
        $size = $params['pageSize'] ?? '20';
        $cursor = $params['cursor'] ?? null;
        if (1 !== preg_match('/\A(?:[1-9]|[1-4][0-9]|50)\z/', $size)
            || (null !== $cursor && 1 !== preg_match('/\A[A-Za-z0-9_-]{1,256}\z/', $cursor))) {
            throw self::invalidRequest();
        }
        try {
            return self::response($this->directory->search($query, (int) $size, $cursor), 65_536);
        } catch (InvalidOrganizerCursor) {
            throw new ProblemHttpException(410, 'CURSOR_EXPIRED');
        } catch (\InvalidArgumentException) {
            throw self::invalidRequest();
        } catch (OrganizerDirectoryUnavailable) {
            throw self::unavailable();
        }
    }

    #[Route('/internal/cms/v1/organizers/{organizerId}', name: 'verifyCmsOrganizer', requirements: ['organizerId' => '.+'], methods: ['GET'], stateless: true)]
    public function verify(Request $request, string $organizerId): JsonResponse
    {
        $this->authorize($request);
        self::parameters($request, []);
        try {
            $organizer = $this->directory->verify($organizerId);
        } catch (\InvalidArgumentException) {
            throw self::invalidRequest();
        } catch (OrganizerDirectoryUnavailable) {
            throw self::unavailable();
        }

        return self::response($organizer ?? throw new ProblemHttpException(404, 'ORGANIZER_NOT_AVAILABLE'), 4_096);
    }

    private function authorize(Request $request): void
    {
        $authorization = $request->headers->all('authorization');
        if (1 !== \count($authorization) || 1 !== preg_match('/\ABearer ([\x21-\x7e]{32,512})\z/i', $authorization[0] ?? '', $match)
            || null === $this->key || 1 !== preg_match('/\A[\x21-\x7e]{32,512}\z/', $this->key)
            || (null !== $this->contentKey && hash_equals($this->contentKey, $match[1]))
            || !(hash_equals($this->key, $match[1]) || (null !== $this->previousKey && hash_equals($this->previousKey, $match[1])))) {
            throw new ProblemHttpException(401, 'SERVICE_AUTH_REQUIRED', headers: ['WWW-Authenticate' => 'Bearer']);
        }
    }

    /**
     * @param list<string> $allowed
     *
     * @return array<string, string>
     */
    private static function parameters(Request $request, array $allowed): array
    {
        $raw = $request->server->getString('QUERY_STRING');
        if ('' === $raw) {
            return [];
        }
        if ([] === $allowed || \strlen($raw) > 4_096) {
            throw self::invalidRequest();
        }

        // PHP's parsed query loses duplicate names and normalizes brackets and dots.
        $params = [];
        foreach (explode('&', $raw) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            if (!\in_array($name, $allowed, true) || isset($params[$name]) || preg_match('/%(?![a-fA-F0-9]{2})/', $value)) {
                throw self::invalidRequest();
            }
            $params[$name] = urldecode($value);
        }

        return $params;
    }

    /** @param array<string, mixed> $data */
    private static function response(array $data, int $limit): JsonResponse
    {
        $json = json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        if (\strlen($json) > $limit) {
            throw self::unavailable();
        }

        return JsonResponse::fromJsonString($json, headers: ['Cache-Control' => 'no-store']);
    }

    private static function invalidRequest(): ProblemHttpException
    {
        return new ProblemHttpException(400, 'INVALID_REQUEST');
    }

    private static function unavailable(): ProblemHttpException
    {
        return new ProblemHttpException(503, 'ORGANIZER_DIRECTORY_UNAVAILABLE');
    }
}
