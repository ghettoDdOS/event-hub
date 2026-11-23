<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\Web\HttpClient;

final class OrganizerDirectorySource
{
    /** @param array<string, mixed> $arguments
     *  @return array<string, mixed>
     */
    public static function read(array $arguments): array
    {
        $origin = (string) getenv('CMS_ORGANIZER_DIRECTORY_URL');
        $parts = parse_url($origin);
        $key = (string) getenv('CMS_ORGANIZER_DIRECTORY_KEY');
        if (filter_var($origin, FILTER_VALIDATE_URL) === false || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true)
            || !preg_match('/^[\x21-\x7e]{32,512}$/D', $key)
            || in_array($key, [(string) getenv('CMS_CONTENT_READ_KEY'), (string) getenv('CMS_CONTENT_READ_PREVIOUS_KEY')], true)) {
            throw new \DomainException('Organizer directory is not available');
        }
        $origin = rtrim($origin, '/') . '/internal/cms/v1/organizers';
        if ($arguments['action'] === 'search') {
            $query = ['query' => $arguments['query'], 'pageSize' => $arguments['pageSize']];
            if ($arguments['cursor'] !== null) {
                $query['cursor'] = $arguments['cursor'];
            }
            return OrganizerDirectory::response(self::get($origin . '?' . http_build_query($query, encoding_type: PHP_QUERY_RFC3986), $key, 65536), $arguments['pageSize']);
        }
        if ($arguments['action'] !== 'verify' || !is_array($arguments['ids']) || count($arguments['ids']) > 100) {
            throw new \DomainException('Invalid organizer operation');
        }
        $items = [];
        foreach ($arguments['ids'] as $id) {
            OrganizerDirectory::id($id);
            $item = OrganizerDirectory::organizer(self::get($origin . '/' . rawurlencode($id), $key, 4096));
            if ($item['id'] !== $id) {
                throw new \DomainException('Organizer identity mismatch');
            }
            $items[] = $item;
        }
        return ['items' => $items, 'nextCursor' => null];
    }

    private static function get(string $url, string $key, int $limit): mixed
    {
        $http = new HttpClient([
            'redirect' => false, 'socketTimeout' => 1, 'streamTimeout' => 1, 'bodyLengthMax' => $limit,
            'disableSslVerification' => false, 'compress' => false, 'useCurl' => false,
            'debugLevel' => 0, 'curlLogFile' => null, 'sendEvents' => false,
            'proxyHost' => '', 'proxyPort' => 80, 'proxyUser' => '', 'proxyPassword' => '',
            'headers' => [], 'cookies' => [],
        ]);
        $http->setContextOptions(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]]);
        $http->setHeader('Authorization', 'Bearer ' . $key);
        $http->setHeader('Accept', 'application/json');
        $http->setHeader('X-Request-ID', bin2hex(random_bytes(16)));
        $body = $http->get($url);
        if (!is_string($body) || strlen($body) > $limit || $http->getError() !== [] || $http->getStatus() !== 200
            || strtolower($http->getContentType()) !== 'application/json' || $http->getHeaders()->get('Content-Encoding') !== null) {
            throw new \DomainException('Organizer directory is not available');
        }
        return json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    }
}
