<?php

declare(strict_types=1);

use App\Module\Operations\Service\RateLimit;
use App\Module\Operations\Service\RateLimitKey;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261123130000;
use Psr\Log\NullLogger;

it('keeps one limit across API connections and persists only an opaque key', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect(class_exists(RateLimit::class))->toBeTrue();
    $limiter = self::getContainer()->get(RateLimit::class);
    $subject = bin2hex(random_bytes(8)).'@example.test';
    $key = self::getContainer()->get(RateLimitKey::class)->subject('probe', $subject);

    try {
        expect($limiter->consume('probe', $key, 1, 60)->isAccepted())->toBeTrue();
        $firstPid = $db->fetchOne('SELECT pg_backend_pid()');
        $db->close();
        self::ensureKernelShutdown();
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        expect($db->fetchOne('SELECT pg_backend_pid()'))->not->toBe($firstPid);
        $result = self::getContainer()->get(RateLimit::class)->consume('probe', $key, 1, 60);
        expect($result->isAccepted())->toBeFalse();
        expect($result->getRemainingTokens())->toBe(0);
        expect($result->getRetryAfter()->getTimestamp())->toBeGreaterThan(time());
        $row = $db->fetchAssociative('SELECT bucket_key, encode(state, \'escape\') AS state_text FROM public.api_rate_limit WHERE bucket_key = ?', ['probe-'.$key]);
        expect($row)->toMatchArray(['bucket_key' => 'probe-'.$key]);
        expect($row['state_text'])->not->toContain($subject);
    } finally {
        $db->executeStatement('DELETE FROM public.api_rate_limit WHERE bucket_key = ?', ['probe-'.$key]);
    }
});

it('bounds the wait for another server holding the bucket lock without spending a token', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $lock = DriverManager::getConnection($db->getParams());
    $key = self::getContainer()->get(RateLimitKey::class)->subject('lock', bin2hex(random_bytes(8)));
    $limiter = self::getContainer()->get(RateLimit::class);
    $lock->beginTransaction();

    try {
        $lock->fetchOne('SELECT pg_advisory_xact_lock(1163285068, hashtext(?))', ['lock-'.$key]);
        $start = hrtime(true);
        expect(fn () => $limiter->consume('lock', $key, 1, 60))->toThrow(DriverException::class, 'lock timeout');
        expect(hrtime(true) - $start)->toBeLessThan(2_000_000_000);
        expect($db->fetchOne('SELECT bucket_key FROM public.api_rate_limit WHERE bucket_key = ?', ['lock-'.$key]))->toBeFalse();
        $lock->commit();
        expect($limiter->consume('lock', $key, 1, 60)->isAccepted())->toBeTrue();
    } finally {
        if ($lock->isTransactionActive()) {
            $lock->rollBack();
        }
        $lock->close();
        $db->executeStatement('DELETE FROM public.api_rate_limit WHERE bucket_key = ?', ['lock-'.$key]);
    }
});

it('refuses to remove shared rate-limit state while a bucket exists', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $key = self::getContainer()->get(RateLimitKey::class)->subject('migration', bin2hex(random_bytes(8)));
    $apply = static function (Connection $db, bool $up): void {
        $migration = new Version20261123130000($db, new NullLogger());
        $up ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    };

    $db->beginTransaction();
    try {
        $apply($db, false);
        expect($db->createSchemaManager()->tablesExist(['api_rate_limit']))->toBeFalse();
        $apply($db, true);
        $db->executeStatement("INSERT INTO public.api_rate_limit (bucket_key, state, expires_at) VALUES (?, '\\x00', CURRENT_TIMESTAMP)", ['migration-'.$key]);
        expect(fn () => $db->transactional(static fn () => $apply($db, false)))
            ->toThrow(DriverException::class, 'Rate-limit buckets exist');
        expect($db->fetchOne('SELECT bucket_key FROM public.api_rate_limit WHERE bucket_key = ?', ['migration-'.$key]))->toBe('migration-'.$key);
    } finally {
        $db->rollBack();
    }
});

it('opens a new interval after the clock boundary and prunes expired buckets in bounded batches', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $limiter = self::getContainer()->get(RateLimit::class);
    $keys = self::getContainer()->get(RateLimitKey::class);
    $first = $keys->subject('clock', bin2hex(random_bytes(8)));
    $second = $keys->subject('clock', bin2hex(random_bytes(8)));

    try {
        expect($limiter->consume('clock', $first, 1, 2)->isAccepted())->toBeTrue();
        expect($limiter->consume('clock', $second, 1, 2)->isAccepted())->toBeTrue();
        expect($limiter->consume('clock', $first, 1, 2)->isAccepted())->toBeFalse();
        expect($limiter->pruneExpired(1))->toBe(0);
        usleep(2_100_000);
        expect($limiter->consume('clock', $first, 1, 60)->isAccepted())->toBeTrue();
        expect($limiter->pruneExpired(1))->toBe(1);
        expect($db->fetchOne('SELECT bucket_key FROM public.api_rate_limit WHERE bucket_key = ?', ['clock-'.$second]))->toBeFalse();
        expect($db->fetchOne('SELECT bucket_key FROM public.api_rate_limit WHERE bucket_key = ?', ['clock-'.$first]))->toBe('clock-'.$first);
    } finally {
        $db->executeStatement('DELETE FROM public.api_rate_limit WHERE bucket_key IN (?, ?)', ['clock-'.$first, 'clock-'.$second]);
    }
});
