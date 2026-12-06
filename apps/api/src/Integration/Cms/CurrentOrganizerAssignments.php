<?php

declare(strict_types=1);

namespace App\Integration\Cms;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class CurrentOrganizerAssignments
{
    private const string UUID = '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/';
    private const int RESPONSE_LIMIT = 32768;
    private const float DEADLINE = 2.0;

    public function __construct(
        #[Autowire(service: 'cms.client')] private HttpClientInterface $client,
        #[Autowire('%env(CMS_API_URL)%')] private string $origin,
        #[Autowire('%env(CMS_READ_KEY)%')] #[\SensitiveParameter] private string $key,
        #[Autowire('%env(default::CMS_ORGANIZER_DIRECTORY_KEY)%')] #[\SensitiveParameter] private ?string $iamKey,
        #[Autowire('%env(default::CMS_ORGANIZER_DIRECTORY_PREVIOUS_KEY)%')] #[\SensitiveParameter] private ?string $previousIamKey,
        private LoggerInterface $logger,
    ) {
    }

    /** Null means CMS could not establish the assignment. */
    public function includes(string $eventId, string $organizerId): ?bool
    {
        if (1 !== preg_match(self::UUID, $eventId)) {
            return null;
        }
        $cmsRequestId = bin2hex(random_bytes(16));
        $assignment = $this->fetch('/events/'.$eventId.'/organizers', true, $cmsRequestId);
        $assigned = false === $assignment ? false : self::matches($assignment, $eventId, $organizerId);
        try {
            $this->logger->notice('cms_assignment_checked', [
                'cmsRequestId' => $cmsRequestId,
                'code' => match ($assigned) {
                    true => 'assigned',
                    false => 'not_assigned',
                    null => 'unavailable',
                },
            ]);
        } catch (\Throwable) {
            // A journal failure must not change the authorization result.
        }

        return $assigned;
    }

    /** @return array{eventIds: list<string>, nextCursor: ?string}|null */
    public function events(string $organizerId, int $limit, ?string $after): ?array
    {
        $query = ['pageSize' => $limit];
        if (null !== $after) {
            $query['afterEventId'] = $after;
        }
        $page = $this->fetch('/organizers/'.rawurlencode($organizerId).'/events?'.http_build_query($query));
        if (!$page instanceof \stdClass || 2 !== \count(get_object_vars($page))
            || !\is_array($page->eventIds ?? null) || \count($page->eventIds) > $limit || !property_exists($page, 'nextCursor')) {
            return null;
        }
        $ids = [];
        $previous = $after ?? '';
        foreach ($page->eventIds as $id) {
            if (!\is_string($id) || 1 !== preg_match(self::UUID, $id) || strcmp($id, $previous) <= 0) {
                return null;
            }
            $ids[] = $previous = $id;
        }
        if (null !== $page->nextCursor && (\count($ids) !== $limit || $page->nextCursor !== $previous)) {
            return null;
        }

        return ['eventIds' => $ids, 'nextCursor' => null === $page->nextCursor ? null : $previous];
    }

    private function fetch(string $path, bool $missingAllowed = false, ?string $cmsRequestId = null): \stdClass|false|null
    {
        if (false === filter_var($this->origin, \FILTER_VALIDATE_URL)
            || 1 !== preg_match('~\Ahttps://[^/\s@?#]+/?\z~', $this->origin)
            || 1 !== preg_match('/\A[\x21-\x7e]{32,512}\z/', $this->key)
            || (null !== $this->iamKey && hash_equals($this->iamKey, $this->key))
            || (null !== $this->previousIamKey && hash_equals($this->previousIamKey, $this->key))) {
            return null;
        }

        $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->key];
        if (null !== $cmsRequestId) {
            $headers['X-Request-ID'] = $cmsRequestId;
        }

        try {
            $response = $this->client->request('GET', rtrim($this->origin, '/').'/internal/content/v1'.$path, [
                'headers' => $headers,
                'buffer' => false, 'max_redirects' => 0, 'timeout' => self::DEADLINE, 'max_duration' => self::DEADLINE,
            ]);
            try {
                $status = $response->getStatusCode();
                $contentType = $response->getHeaders(false)['content-type'][0] ?? '';
                if ($missingAllowed && 404 === $status && 1 === preg_match('/\Aapplication\/problem\+json(?:;|\z)/i', $contentType)) {
                    return false;
                }
                if (200 !== $status || 1 !== preg_match('/\Aapplication\/json(?:;|\z)/i', $contentType)) {
                    return null;
                }
                $body = '';
                foreach ($this->client->stream($response, self::DEADLINE) as $chunk) {
                    if ($chunk->isTimeout()) {
                        return null;
                    }
                    $part = $chunk->getContent();
                    if (\strlen($body) + \strlen($part) > self::RESPONSE_LIMIT) {
                        return null;
                    }
                    $body .= $part;
                }

                $decoded = json_decode($body, false, 8, \JSON_THROW_ON_ERROR);

                return $decoded instanceof \stdClass ? $decoded : null;
            } finally {
                $response->cancel();
            }
        } catch (TransportExceptionInterface|\JsonException) {
            return null;
        }
    }

    private static function matches(mixed $assignment, string $eventId, string $organizerId): ?bool
    {
        if (!$assignment instanceof \stdClass || 3 !== \count(get_object_vars($assignment))
            || $eventId !== ($assignment->eventId ?? null) || !\is_array($assignment->organizerIds ?? null)
            || \count($assignment->organizerIds) > 100 || !\is_string($assignment->checkedAt ?? null)
            || 1 !== preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]+)?Z\z/', $assignment->checkedAt)) {
            return null;
        }
        try {
            new \DateTimeImmutable($assignment->checkedAt);
            if (false !== \DateTimeImmutable::getLastErrors()) {
                return null;
            }
        } catch (\DateMalformedStringException) {
            return null;
        }
        $seen = [];
        foreach ($assignment->organizerIds as $id) {
            if (!\is_string($id) || mb_strlen($id, 'UTF-8') > 128 || 1 !== preg_match('/\A\S+\z/u', $id)
                || isset($seen[$id])) {
                return null;
            }
            $seen[$id] = true;
        }

        return \in_array($organizerId, $assignment->organizerIds, true);
    }
}
