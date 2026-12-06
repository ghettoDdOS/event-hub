<?php

declare(strict_types=1);

namespace EventHub\Content;

final class ServiceApi
{
    /** @param array<string, mixed> $server
     *  @param array{current: string, previous: string, directory: string} $settings
     *  @param callable(string, array<string, mixed>): (array<string, mixed>|string) $dispatch
     *  @param (callable(array{requestId: string, status: int}): void)|null $recordAssignment
     *  @return array{status: int, headers: array<string, string>, body: string}
     */
    public static function handle(array $server, string $body, array $settings, callable $dispatch, ?callable $recordAssignment = null): array
    {
        $requestId = $server['HTTP_X_REQUEST_ID'] ?? '';
        $correlatable = is_string($requestId) && preg_match('/\A[0-9a-f]{32}\z/', $requestId) === 1;
        if (!is_string($requestId) || !preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $requestId)) {
            $requestId = bin2hex(random_bytes(16));
        }
        $headers = ['Cache-Control' => 'no-store', 'X-Request-ID' => $requestId, 'Content-Type' => 'application/json; charset=utf-8'];
        $status = 200;
        $operation = null;
        $started = hrtime(true);
        try {
            $authorization = $server['HTTP_AUTHORIZATION'] ?? '';
            if (!is_string($authorization) || !preg_match('/^Bearer ([\x21-\x7e]{32,512})$/iD', $authorization, $match)) {
                throw new ServiceProblem(401, 'SERVICE_AUTH_REQUIRED');
            }
            $current = $settings['current'];
            $previous = $settings['previous'];
            foreach ([$current, $previous] as $key) {
                if (($key !== '' && (!preg_match('/^[\x21-\x7e]{32,512}$/D', $key) || $key === $settings['directory'])) || $current === '') {
                    throw new ServiceProblem(503, 'CONTENT_NOT_READY');
                }
            }
            if (!hash_equals($current, $match[1]) && ($previous === '' || !hash_equals($previous, $match[1]))) {
                throw new ServiceProblem(401, 'SERVICE_AUTH_REQUIRED');
            }
            [$operation, $arguments] = self::request($server, $body);
            $result = $dispatch($operation, $arguments);
            $body = is_string($result) ? $result : json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $limit = ['snapshot' => 1048576, 'page' => 4194304, 'assignments' => 32768, 'organizerEvents' => 32768][$operation];
            if (strlen($body) > $limit) {
                throw new ServiceProblem(503, 'CONTENT_LIMIT_EXCEEDED');
            }
            if (hrtime(true) - $started > 2_000_000_000) {
                throw new ServiceProblem(503, 'CONTENT_NOT_READY');
            }
        } catch (\Throwable $error) {
            $status = $error instanceof ServiceProblem ? $error->status : 503;
            $code = $error instanceof ServiceProblem ? $error->problemCode : 'CONTENT_NOT_READY';
            if ($status === 401) {
                $headers['WWW-Authenticate'] = 'Bearer';
            }
            $headers['Content-Type'] = 'application/problem+json; charset=utf-8';
            $body = json_encode([
                'type' => 'urn:eventhub:cms:' . strtolower(str_replace('_', '-', $code)),
                'title' => 'CMS content request could not be completed',
                'status' => $status, 'code' => $code, 'requestId' => $requestId,
            ], JSON_THROW_ON_ERROR);
        }

        if ($operation === 'assignments' && $correlatable && $recordAssignment !== null) {
            try {
                $recordAssignment(['requestId' => $requestId, 'status' => $status]);
            } catch (\Throwable) {
                // A journal failure must not change the service response.
            }
        }

        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    /** @param array<string, mixed> $server
     *  @return array{string, array<string, mixed>}
     */
    private static function request(array $server, string $body): array
    {
        $uri = (string) ($server['REQUEST_URI'] ?? '');
        $path = parse_url($uri, PHP_URL_PATH);
        if (is_string($path) && preg_match('#^/internal/content/v(?!1/)[^/]+/#D', $path)) {
            throw new ServiceProblem(404, 'UNSUPPORTED_API_VERSION');
        }
        if (!is_string($path) || str_contains($uri, '#')) {
            throw new ServiceProblem(400, 'INVALID_REQUEST');
        }
        $method = $server['REQUEST_METHOD'] ?? '';
        $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
        if ($method === 'GET' && $body === '' && preg_match('#^/internal/content/v1/organizers/([^/]+)/events$#D', $path, $match)) {
            $id = rawurldecode($match[1]);
            if (preg_match('/^\S+$/uD', $id) !== 1 || mb_strlen($id) > 128 || preg_match('/[\x00-\x1f\x7f]/', $id)) {
                throw new ServiceProblem(400, 'INVALID_REQUEST');
            }
            $options = self::assignmentPageOptions($uri, $uuid);
            return ['organizerEvents', ['organizerId' => $id] + $options];
        }
        if (str_contains($uri, '?')) {
            throw new ServiceProblem(400, 'INVALID_REQUEST');
        }
        if ($path === '/internal/content/v1/snapshots' && $method === 'POST') {
            if (strlen($body) > 1024 || (int) ($server['CONTENT_LENGTH'] ?? 0) > 1024) {
                throw new ServiceProblem(413, 'REQUEST_TOO_LARGE');
            }
            if (strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
                throw new ServiceProblem(415, 'UNSUPPORTED_MEDIA_TYPE');
            }
            try {
                $data = json_decode($body, false, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                throw new ServiceProblem(400, 'INVALID_REQUEST');
            }
            if (!$data instanceof \stdClass || array_diff(array_keys(get_object_vars($data)), ['pageSize']) !== []) {
                throw new ServiceProblem(400, 'INVALID_REQUEST');
            }
            $size = property_exists($data, 'pageSize') ? $data->pageSize : 50;
            if (!is_int($size) || $size < 1 || $size > 100) {
                throw new ServiceProblem(400, 'INVALID_REQUEST');
            }

            return ['snapshot', ['pageSize' => $size]];
        }
        if ($method === 'GET' && $body === '' && preg_match('#^/internal/content/v1/events/(' . $uuid . ')/organizers$#D', $path, $match)) {
            return ['assignments', ['eventId' => $match[1]]];
        }
        if ($method === 'GET' && $body === '' && preg_match('#^/internal/content/v1/snapshots/(' . $uuid . ')/pages/(0|[1-9][0-9]{0,3})$#D', $path, $match)) {
            $token = $server['HTTP_X_SNAPSHOT_TOKEN'] ?? '';
            if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $token) || (int) $match[2] > 4095) {
                throw new ServiceProblem(400, 'INVALID_REQUEST');
            }

            return ['page', ['snapshotId' => $match[1], 'page' => (int) $match[2], 'token' => $token]];
        }
        throw new ServiceProblem(400, 'INVALID_REQUEST');
    }

    /** @return array{pageSize: int, afterEventId: ?string} */
    private static function assignmentPageOptions(string $uri, string $uuid): array
    {
        $query = parse_url($uri, PHP_URL_QUERY);
        $options = [];
        if (is_string($query) && $query !== '') {
            foreach (explode('&', $query) as $pair) {
                [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
                $name = rawurldecode($name);
                $pattern = match ($name) {
                    'pageSize' => '/^(?:[1-9][0-9]?|100)$/D',
                    'afterEventId' => '/^' . $uuid . '$/D',
                    default => null,
                };
                $value = rawurldecode($value);
                if ($pattern === null || isset($options[$name]) || preg_match($pattern, $value) !== 1) {
                    throw new ServiceProblem(400, 'INVALID_REQUEST');
                }
                $options[$name] = $value;
            }
        }

        return ['pageSize' => (int) ($options['pageSize'] ?? 50), 'afterEventId' => $options['afterEventId'] ?? null];
    }
}
