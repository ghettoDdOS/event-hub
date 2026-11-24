<?php

declare(strict_types=1);

use App\Module\Identity\InvalidOrganizerCursor;
use App\Module\Identity\OrganizerDirectory;
use App\Module\Identity\OrganizerDirectoryUnavailable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

function directoryAccount(Connection $db, int $number, string $role = 'organizer', bool $active = true): string
{
    $id = sprintf('abcd0000-0000-4000-8000-%012d', $number);
    $name = "Directory 3.7 %_ $number";
    $email = "fixture-$number@organizer-directory.example.test";
    $db->executeStatement(<<<'SQL'
        INSERT INTO identity_account (id, email_key, delivery_email, display_name, password_hash, locale, email_verified_at, active)
        VALUES (?, ?, ?, ?, 'fixture', 'en', statement_timestamp(), CAST(? AS boolean))
        SQL, [$id, $email, $email, $name, $active ? 'true' : 'false']);
    $db->executeStatement('INSERT INTO identity_account_role (account_id, role) VALUES (?, ?)', [$id, $role]);

    return $id;
}

it('returns at most one page of minimal current organizer items with query-bound continuation', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $directory = self::getContainer()->get(OrganizerDirectory::class);
    try {
        directoryAccount($db, 0, 'admin');
        directoryAccount($db, 1, active: false);
        $first = directoryAccount($db, 2);
        $second = directoryAccount($db, 3);
        $third = directoryAccount($db, 4);
        $page = $directory->search('directory 3.7 %_', 1);
        expect($page['items'])->toBe([['id' => $first, 'displayName' => 'Directory 3.7 %_ 2']])
            ->and($page['nextCursor'])->toMatch('/\A[A-Za-z0-9_-]{1,256}\z/');
        $cursor = $page['nextCursor'];
        expect(fn () => $directory->search('unrelated query', 1, $cursor))->toThrow(InvalidOrganizerCursor::class)
            ->and(fn () => $directory->search('directory 3.7 %_', 1, $cursor.'x'))->toThrow(InvalidOrganizerCursor::class);
        expect($directory->search('directory 3.7 %_', 2, $cursor))->toBe([
            'items' => [['id' => $second, 'displayName' => 'Directory 3.7 %_ 3'], ['id' => $third, 'displayName' => 'Directory 3.7 %_ 4']],
            'nextCursor' => null,
        ])
            ->and($directory->search('fixture-2@organizer-directory.example.test'))->toBe(['items' => [], 'nextCursor' => null])
            ->and($directory->search($first))->toBe(['items' => [['id' => $first, 'displayName' => 'Directory 3.7 %_ 2']], 'nextCursor' => null])
            ->and($directory->search(strtoupper($first)))->toBe(['items' => [], 'nextCursor' => null]);
        foreach ([['a', 1], [str_repeat('a', 129), 1], ['  ', 1], ['okay', 51], ['okay', 0], ["a\0b", 1]] as [$query, $limit]) {
            expect(fn () => $directory->search($query, $limit))->toThrow(InvalidArgumentException::class);
        }
    } finally {
        $db->executeStatement("DELETE FROM identity_account_role WHERE account_id IN (
            SELECT id FROM identity_account WHERE email_key LIKE '%@organizer-directory.example.test')");
        $db->executeStatement("DELETE FROM identity_account WHERE email_key LIKE '%@organizer-directory.example.test'");
    }
});

it('keeps lookup case-sensitive, treats IDs as opaque and observes a committed role revoke', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $directory = self::getContainer()->get(OrganizerDirectory::class);
    $account = directoryAccount($db, 11);
    $other = DriverManager::getConnection($db->getParams());
    try {
        expect($directory->verify($account))->toBe(['id' => $account, 'displayName' => 'Directory 3.7 %_ 11'])
            ->and($directory->verify(strtoupper($account)))->toBeNull()
            ->and($directory->verify('0'))->toBeNull()
            ->and($directory->verify('opaque:Организатор/id'))->toBeNull()
            ->and($directory->verify(str_repeat('Ж', 128)))->toBeNull();
        foreach (['', 'one two', str_repeat('Ж', 129), "\0", "\xFF"] as $invalid) {
            expect(fn () => $directory->verify($invalid))->toThrow(InvalidArgumentException::class);
        }
        $other->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role = 'organizer'", [$account]);
        expect($directory->verify($account))->toBeNull()
            ->and($directory->search($account))->toBe(['items' => [], 'nextCursor' => null]);
    } finally {
        $other->close();
        $db->executeStatement('DELETE FROM identity_account_role WHERE account_id = ?', [$account]);
        $db->executeStatement('DELETE FROM identity_account WHERE id = ?', [$account]);
    }
});

it('distinguishes a bounded storage failure from a successful empty lookup', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $directory = self::getContainer()->get(OrganizerDirectory::class);
    $holder = DriverManager::getConnection($db->getParams());
    $holder->beginTransaction();
    try {
        $holder->executeStatement('LOCK TABLE public.identity_account IN ACCESS EXCLUSIVE MODE');
        $start = hrtime(true);
        expect(fn () => $directory->verify('missing'))->toThrow(OrganizerDirectoryUnavailable::class, 'Organizer directory unavailable.');
        expect(hrtime(true) - $start)->toBeLessThan(2_000_000_000);
    } finally {
        $holder->rollBack();
        $holder->close();
    }
    expect($directory->verify('missing'))->toBeNull()
        ->and($directory->search('nonexistent organizer 3.7'))->toBe(['items' => [], 'nextCursor' => null]);
});
