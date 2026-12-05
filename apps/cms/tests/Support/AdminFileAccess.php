<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class AdminFileAccess
{
    public static function run(int $groupId, callable $test): void
    {
        self::withPermissions(
            '/bitrix/admin',
            '/bitrix/admin/iblock_element_edit.php',
            [$groupId],
            $test,
        );
    }

    /** @param list<int> $groupIds */
    public static function eventHubOnly(array $groupIds, callable $test): void
    {
        $route = '/bitrix/admin/eventhub_content.php';
        self::withPermissions($route, $route, $groupIds, $test);
    }

    /** @param list<int> $groupIds */
    private static function withPermissions(string $target, string $checkPath, array $groupIds, callable $test): void
    {
        Cms::boot();
        if ($groupIds === [] || min($groupIds) <= 2) {
            throw new \InvalidArgumentException('Only a temporary test group may receive administrator file access');
        }
        $path = '/var/www/html' . dirname($target) . '/.access.php';
        $lock = fopen('/tmp/eventhub-test-admin-acl.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Another administrator ACL test is running');
        }
        $read = static function () use ($path): array {
            $PERM = [];
            if (is_file($path)) {
                require $path;
            }

            return $PERM;
        };
        try {
            $original = is_file($path) ? file_get_contents($path) : null;
            $mode = $original === null ? null : fileperms($path);
            if ($original === false || $mode === false || is_link($path)) {
                throw new \RuntimeException('Cannot preserve administrator ACL');
            }
            $permissions = $read();
            $expected = $permissions;
            $entry = basename($target);
            foreach ($groupIds as $groupId) {
                $expected[$entry]['G' . $groupId] = 'R';
            }
            $app = $GLOBALS['APPLICATION'];
            try {
                $app->SetFileAccessPermission($target, $expected[$entry]);
                if ($read() !== $expected) {
                    throw new \RuntimeException('Temporary administrator ACL was not applied exactly');
                }
                foreach ($groupIds as $groupId) {
                    if ($app->GetFileAccessPermission($checkPath, ['G' . $groupId]) !== 'R') {
                        throw new \RuntimeException('Temporary administrator ACL is not effective');
                    }
                }
                $test();
            } finally {
                // Preserve unrelated concurrent edits rather than overwriting someone else's ACL.
                if ($read() !== $expected) {
                    throw new \RuntimeException('Administrator ACL changed concurrently; inspect the isolated test runtime');
                }
                $restored = $original === null
                    ? unlink($path)
                    : file_put_contents($path, $original) === strlen($original) && chmod($path, $mode & 0777);
                if (!$restored) {
                    throw new \RuntimeException('Cannot restore administrator ACL');
                }
                opcache_invalidate($path, true);
                $GLOBALS['CACHE_MANAGER']->CleanDir('menu');
                \CBitrixComponent::clearComponentCache('bitrix:menu');
                $app->FILE_PERMISSION_CACHE = [];
                if (($original === null ? file_exists($path) : file_get_contents($path) !== $original) || $read() !== $permissions) {
                    throw new \RuntimeException('Administrator ACL restoration verification failed');
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
