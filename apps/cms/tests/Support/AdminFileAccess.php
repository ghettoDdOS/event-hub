<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class AdminFileAccess
{
    public static function run(int $groupId, callable $test): void
    {
        Cms::boot();
        if ($groupId <= 2) {
            throw new \InvalidArgumentException('Only a temporary test group may receive administrator file access');
        }
        $path = '/var/www/html/bitrix/.access.php';
        $lock = fopen('/tmp/eventhub-test-admin-acl.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Another administrator ACL test is running');
        }
        $original = file_get_contents($path);
        $mode = fileperms($path) & 0777;
        if ($original === false) {
            throw new \RuntimeException('Cannot preserve administrator ACL');
        }
        $read = static function () use ($path): array {
            $PERM = [];
            require $path;

            return $PERM;
        };
        $permissions = $read();
        $expected = $permissions;
        $expected['admin']['G' . $groupId] = 'R';
        try {
            $GLOBALS['APPLICATION']->SetFileAccessPermission('/bitrix/admin', $expected['admin']);
            if ($read() !== $expected
                || $GLOBALS['APPLICATION']->GetFileAccessPermission('/bitrix/admin/iblock_element_edit.php', ['G' . $groupId]) !== 'R') {
                throw new \RuntimeException('Temporary administrator ACL was not applied exactly');
            }
            $test();
        } finally {
            // Preserve unrelated concurrent edits rather than overwriting someone else's ACL.
            if ($read() !== $expected) {
                throw new \RuntimeException('Administrator ACL changed concurrently; inspect the isolated test runtime');
            }
            if (file_put_contents($path, $original) !== strlen($original) || !chmod($path, $mode)) {
                throw new \RuntimeException('Cannot restore administrator ACL');
            }
            opcache_invalidate($path, true);
            $GLOBALS['CACHE_MANAGER']->CleanDir('menu');
            \CBitrixComponent::clearComponentCache('bitrix:menu');
            $GLOBALS['APPLICATION']->FILE_PERMISSION_CACHE = [];
            if (file_get_contents($path) !== $original || $read() !== $permissions) {
                throw new \RuntimeException('Administrator ACL restoration verification failed');
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
