<?php

declare(strict_types=1);

namespace App\Module\Catalog\Service;

use App\Module\Content\ContentReadProvider;
use App\Shared\Http\ProblemHttpException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-import-type CatalogFilters from ContentReadProvider
 */
final readonly class CatalogQuery
{
    private const string ID = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';

    public function __construct(#[Autowire('%kernel.secret%')] #[\SensitiveParameter] private string $secret)
    {
    }

    /**
     * @return array{filters: CatalogFilters, limit: int, after: ?string, generation: ?int, scope: string}
     */
    public function parse(#[\SensitiveParameter] string $raw): array
    {
        $params = self::parameters($raw);
        $locale = $params['locale'] ?? null;
        if ('ru' !== $locale && 'en' !== $locale) {
            throw new ProblemHttpException(400, 'INVALID_LOCALE');
        }
        $filters = ['locale' => $locale];
        $query = $params['q'] ?? null;
        if (null !== $query) {
            if (!mb_check_encoding($query, 'UTF-8') || mb_strlen($query, 'UTF-8') > 200
                || !preg_match('/\S/u', $query) || str_contains($query, "\0")) {
                throw self::invalid();
            }
            $filters['q'] = $query;
        }
        foreach (['cityId', 'topicId'] as $key) {
            if (isset($params[$key])) {
                if (1 !== preg_match('/\A'.self::ID.'\z/', $params[$key])) {
                    throw self::invalid();
                }
                $filters[$key] = $params[$key];
            }
        }
        foreach (['fromDate', 'toDate'] as $key) {
            if (isset($params[$key])) {
                if (1 !== preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $params[$key], $date)
                    || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
                    throw self::invalid();
                }
                $filters[$key] = $params[$key];
            }
        }
        if (isset($filters['fromDate'], $filters['toDate']) && $filters['fromDate'] > $filters['toDate']) {
            throw self::invalid();
        }
        $onlyAvailable = $params['onlyAvailable'] ?? 'false';
        if (!\in_array($onlyAvailable, ['false', 'true'], true)) {
            throw self::invalid();
        }
        $filters['onlyAvailable'] = 'true' === $onlyAvailable;
        $size = $params['pageSize'] ?? '20';
        if (1 !== preg_match('/\A(?:[1-9][0-9]?|100)\z/', $size)) {
            throw self::invalid();
        }
        $scope = json_encode([$filters, (int) $size], \JSON_THROW_ON_ERROR);
        $after = $generation = null;
        if (isset($params['cursor'])) {
            $cursor = $params['cursor'];
            if (1 !== preg_match('/\A((0|[1-9][0-9]{0,17})\.('.self::ID.'))\.([0-9a-f]{64})\z/', $cursor, $parts)
                || !hash_equals($this->signature($scope, $parts[1]), $parts[4])) {
                throw new ProblemHttpException(400, 'INVALID_CURSOR');
            }
            $generation = (int) $parts[2];
            $after = $parts[3];
        }

        return ['filters' => $filters, 'limit' => (int) $size, 'after' => $after, 'generation' => $generation, 'scope' => $scope];
    }

    public function continuation(#[\SensitiveParameter] string $scope, int $generation, ?string $after): ?string
    {
        if (null === $after) {
            return null;
        }
        $position = $generation.'.'.$after;

        return $position.'.'.$this->signature($scope, $position);
    }

    private function signature(#[\SensitiveParameter] string $scope, string $position): string
    {
        return hash_hmac('sha256', "catalog.event-id.asc.v1\0".$scope."\0".$position, $this->secret);
    }

    /** @return array<string, string> */
    private static function parameters(#[\SensitiveParameter] string $raw): array
    {
        if ('' === $raw) {
            return [];
        }
        if (\strlen($raw) > 8192) {
            throw self::invalid();
        }
        $params = [];
        foreach (explode('&', $raw) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            if (!\in_array($name, ['locale', 'q', 'cityId', 'topicId', 'fromDate', 'toDate', 'onlyAvailable', 'pageSize', 'cursor'], true)
                || isset($params[$name]) || preg_match('/%(?![a-fA-F0-9]{2})/', $value)) {
                throw self::invalid();
            }
            $params[$name] = urldecode($value);
        }

        return $params;
    }

    private static function invalid(): ProblemHttpException
    {
        return new ProblemHttpException(400, 'INVALID_CATALOG_FILTER');
    }
}
