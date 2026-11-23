<?php

declare(strict_types=1);

use EventHub\Content\OrganizerDirectory;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\DirectoryHttp;
use EventHub\Content\Tests\Support\DirectoryRequestGuard;

beforeAll(function (): void {
    Cms::boot();
    Bitrix\Main\Loader::includeModule('eventhub.content');
});

it('searches and verifies opaque organizers through authenticated certificate verified HTTPS without a role cache', function (): void {
    $server = new DirectoryHttp();
    try {
        $opaque = 'Organизатор/opaque?+%';
        $server->state(['items' => [['id' => $opaque, 'displayName' => 'Organizer A']], 'nextCursor' => null]);
        $result = OrganizerDirectory::search('Organizer A', 20);
        expect($result)->toBe(['items' => [['id' => $opaque, 'displayName' => 'Organizer A']], 'nextCursor' => null]);
        $request = $server->observed();
        parse_str(parse_url($request['uri'], PHP_URL_QUERY), $query);
        expect($request['authenticated'])->toBeTrue()->and($request['cookies'])->toBeFalse()
            ->and($query)->toBe(['query' => 'Organizer A', 'pageSize' => '20']);
        expect(OrganizerDirectory::verifyMany([$opaque]))->toBe([['id' => $opaque, 'displayName' => 'Organizer A']])
            ->and($server->observed()['uri'])->toBe('/internal/cms/v1/organizers/' . rawurlencode($opaque));
        $server->state(['items' => []]);
        expect(fn() => OrganizerDirectory::verifyMany([$opaque]))->toThrow(DomainException::class);
    } finally {
        $server->close();
    }
});

it('rejects incompatible, oversized, redirected, revoked and stalled directory responses without exposing credentials', function (array $state): void {
    $server = new DirectoryHttp();
    try {
        $server->state($state);
        $start = microtime(true);
        try {
            OrganizerDirectory::search('Organizer');
            test()->fail('Unsafe directory response was accepted');
        } catch (DomainException $error) {
            expect(str_contains($error->getMessage(), $server->key))->toBeFalse()
                ->and(microtime(true) - $start)->toBeLessThan(2.3);
        }
    } finally {
        $server->close();
    }
})->with([
    'unknown fields' => [['items' => [['id' => 'opaque-A', 'displayName' => 'A', 'roles' => ['admin']]]]],
    'duplicate IDs' => [['items' => [['id' => 'opaque-A', 'displayName' => 'A'], ['id' => 'opaque-A', 'displayName' => 'A']]]],
    'wrong body' => [['raw' => '{"items":[],"nextCursor":null,"roles":["admin"]}']],
    'oversized body' => [['raw' => '{"items":[],"nextCursor":null}' . str_repeat(' ', 65536)]],
    'wrong content type' => [['items' => [], 'type' => 'text/html']],
    'redirect' => [['status' => 302, 'location' => 'https://example.test/credential-capture']],
    'revoked' => [['status' => 404]],
    'unavailable' => [['status' => 503]],
    'stalled' => [['delay' => 3000000]],
]);

it('rejects unsafe directory origins, shared keys and invalid IDs before any request and never bypasses TLS verification', function (): void {
    $server = new DirectoryHttp();
    try {
        foreach (['http://127.0.0.1', 'https://user:password@localhost', 'https://localhost/path', 'https://localhost/?query=1'] as $origin) {
            putenv('CMS_ORGANIZER_DIRECTORY_URL=' . $origin);
            expect(fn() => OrganizerDirectory::search('Organizer'))->toThrow(DomainException::class);
        }
        putenv('CMS_ORGANIZER_DIRECTORY_URL=' . $server->origin);
        putenv('CMS_CONTENT_READ_KEY=' . $server->key);
        expect(fn() => OrganizerDirectory::search('Organizer'))->toThrow(DomainException::class);
        putenv('CMS_CONTENT_READ_KEY=' . bin2hex(random_bytes(32)));
        foreach (['', 'contains space', str_repeat('x', 129)] as $id) {
            expect(fn() => OrganizerDirectory::verifyMany([$id]))->toThrow(DomainException::class);
        }
        putenv('SSL_CERT_FILE=/nonexistent/directory-certificate.pem');
        expect(fn() => OrganizerDirectory::search('Organizer'))->toThrow(DomainException::class);
    } finally {
        $server->close();
    }
});

it('validates the complete bounded selection before normalization and verifies all one hundred identities within one deadline', function (): void {
    $server = new DirectoryHttp();
    try {
        foreach ([[[]], [['id' => 'opaque-A']], [null], ['duplicate', 'duplicate'], array_fill(0, 101, 'x')] as $ids) {
            expect(fn() => OrganizerDirectory::verifyMany($ids))->toThrow(DomainException::class);
        }
        $items = array_map(static fn(int $n): array => ['id' => 'opaque-' . $n, 'displayName' => 'Organizer ' . $n], range(1, 100));
        $server->state(['items' => $items]);
        expect(OrganizerDirectory::verifyMany(array_column($items, 'id')))->toBe($items);
    } finally {
        $server->close();
    }
});

it('restores the exact persisted directory request hooks after nested callbacks including failures', function (bool $throws): void {
    $db = Bitrix\Main\Application::getConnection();
    $class = $db->getSqlHelper()->forSql(DirectoryRequestGuard::class);
    $ids = static fn(): array => $db->query("SELECT ID FROM b_module_to_module WHERE TO_CLASS='$class' ORDER BY ID")->fetchAll();
    $before = $ids();
    $outer = new DirectoryHttp();
    $inner = new DirectoryHttp();
    try {
        $outer->adminRequests(function () use ($inner, $ids, $throws): void {
            $outerIds = $ids();
            $callback = static function () use ($ids, $outerIds, $throws): void {
                expect(count($ids()))->toBe(count($outerIds) + 1);
                if ($throws) {
                    throw new DomainException('Fixture callback failure');
                }
            };
            if ($throws) {
                expect(fn() => $inner->adminRequests($callback))->toThrow(DomainException::class, 'Fixture callback failure');
            } else {
                $inner->adminRequests($callback);
            }
            expect($ids() === $outerIds)->toBeTrue();
        });
        expect($ids() === $before)->toBeTrue();
    } finally {
        $inner->close();
        $outer->close();
    }
})->with(['success' => false, 'failure' => true]);
