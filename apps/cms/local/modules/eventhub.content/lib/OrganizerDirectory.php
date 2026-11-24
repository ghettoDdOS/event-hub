<?php

declare(strict_types=1);

namespace EventHub\Content;

final class OrganizerDirectory
{
    /** @return array{items: list<array{id: string, displayName: string}>, nextCursor: ?string} */
    public static function search(string $query, int $pageSize = 20, ?string $cursor = null): array
    {
        if (!mb_check_encoding($query, 'UTF-8') || mb_strlen($query) < 2 || mb_strlen($query) > 128 || !preg_match('/\S/u', $query)
            || $pageSize < 1 || $pageSize > 50 || ($cursor !== null && !preg_match('/^[A-Za-z0-9_-]{1,256}$/D', $cursor))) {
            throw new \DomainException('Invalid organizer search');
        }
        return self::response(ServiceProcess::request('directory', ['action' => 'search', 'query' => $query, 'pageSize' => $pageSize, 'cursor' => $cursor]), $pageSize);
    }

    /** @param array<array-key, mixed> $ids
     *  @return list<array{id: string, displayName: string}>
     */
    public static function verifyMany(array $ids): array
    {
        if (!array_is_list($ids) || count($ids) > 100 || count(array_unique($ids, SORT_STRING)) !== count($ids)) {
            throw new \DomainException('Invalid organizer selection');
        }
        foreach ($ids as $id) {
            self::id($id);
        }
        if ($ids === []) {
            return [];
        }
        $result = self::response(ServiceProcess::request('directory', ['action' => 'verify', 'ids' => $ids]), 100);
        if (array_column($result['items'], 'id') !== $ids || $result['nextCursor'] !== null) {
            throw new \DomainException('Organizer verification failed');
        }
        return $result['items'];
    }

    public static function id(mixed $id): string
    {
        if (!is_string($id) || !mb_check_encoding($id, 'UTF-8') || mb_strlen($id) < 1 || mb_strlen($id) > 128 || !preg_match('/^\S+$/uD', $id)) {
            throw new \DomainException('Invalid organizer identity');
        }
        return $id;
    }

    /** @return array{id: string, displayName: string} */
    public static function organizer(mixed $item): array
    {
        if (!is_array($item) || count($item) !== 2 || !array_key_exists('id', $item) || !array_key_exists('displayName', $item)
            || !is_string($item['displayName']) || !mb_check_encoding($item['displayName'], 'UTF-8')
            || mb_strlen($item['displayName']) < 1 || mb_strlen($item['displayName']) > 256 || !preg_match('/\S/u', $item['displayName'])) {
            throw new \DomainException('Incompatible organizer response');
        }
        return ['id' => self::id($item['id']), 'displayName' => $item['displayName']];
    }

    /** @return array{items: list<array{id: string, displayName: string}>, nextCursor: ?string} */
    public static function response(mixed $result, int $limit): array
    {
        if (!is_array($result) || count($result) !== 2 || !isset($result['items']) || !array_key_exists('nextCursor', $result)
            || !is_array($result['items']) || !array_is_list($result['items']) || count($result['items']) > $limit
            || ($result['nextCursor'] !== null && (!is_string($result['nextCursor']) || !preg_match('/^[A-Za-z0-9_-]{1,256}$/D', $result['nextCursor'])))) {
            throw new \DomainException('Incompatible organizer response');
        }
        $items = array_map(self::organizer(...), $result['items']);
        $ids = array_column($items, 'id');
        if (count(array_unique($ids, SORT_STRING)) !== count($ids)) {
            throw new \DomainException('Duplicate organizer response');
        }
        return ['items' => $items, 'nextCursor' => $result['nextCursor']];
    }
}
