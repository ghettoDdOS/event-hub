<?php

declare(strict_types=1);

namespace App\Module\Catalog\Controller;

use App\Module\Catalog\Service\CatalogEventView;
use App\Module\Catalog\Service\CatalogQuery;
use App\Module\Content\GenerationChanged;
use App\Module\Content\SyncFailure;
use App\Module\Content\UnknownEvent;
use App\Module\Identity\AccountPrincipal;
use App\Shared\Http\ProblemHttpException;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class CatalogEventController
{
    public function __construct(private Security $security, private CatalogEventView $events, private CatalogQuery $query)
    {
    }

    #[Route('/api/events', name: 'listCatalogEvents', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $query = $this->query->parse($request->server->getString('QUERY_STRING'));
        try {
            $page = $this->events->page($query['filters'], $query['limit'], $query['after'], $query['generation']);
        } catch (GenerationChanged) {
            throw new ProblemHttpException(409, 'CATALOG_GENERATION_CHANGED');
        } catch (DriverException|SyncFailure|\JsonException|\UnexpectedValueException) {
            throw new ProblemHttpException(503, 'CATALOG_UNAVAILABLE');
        }

        return new JsonResponse([
            'items' => $page['items'],
            'nextCursor' => $this->query->continuation($query['scope'], $page['generation'], $page['nextAfter']),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/events/{eventId}', name: 'getCatalogEvent', defaults: ['_identity_current' => true], methods: ['GET'])]
    public function details(Request $request, string $eventId): JsonResponse
    {
        $locale = $request->query->all()['locale'] ?? null;
        if ('ru' !== $locale && 'en' !== $locale) {
            throw new ProblemHttpException(400, 'INVALID_LOCALE');
        }

        return $this->respond($eventId, $locale);
    }

    #[Route('/api/events/{eventId}/availability', name: 'getCatalogEventAvailability', defaults: ['_identity_current' => true], methods: ['GET'])]
    public function availability(string $eventId): JsonResponse
    {
        return $this->respond($eventId, null);
    }

    private function respond(string $eventId, ?string $locale): JsonResponse
    {
        if (1 !== preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $eventId)) {
            throw new ProblemHttpException(400, 'INVALID_EVENT_ID');
        }
        $viewer = $this->security->getUser();
        try {
            $event = $this->events->read($eventId, $locale, $viewer instanceof AccountPrincipal ? $viewer : null);
        } catch (UnknownEvent) {
            throw new ProblemHttpException(404, 'EVENT_NOT_FOUND');
        } catch (DriverException|GenerationChanged|\UnexpectedValueException) {
            throw new ProblemHttpException(503, 'CATALOG_UNAVAILABLE');
        }

        return new JsonResponse($event['body'], headers: ['Cache-Control' => 'no-store'] + ($event['hidden'] ? ['X-Robots-Tag' => 'noindex'] : []));
    }
}
