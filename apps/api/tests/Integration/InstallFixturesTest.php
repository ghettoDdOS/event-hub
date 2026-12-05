<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Process;

function installIdentityFixtures(string $enabled = 'yes', string $password = 'fixture-original-password'): Process
{
    $database = getenv('TEST_DATABASE_URL');
    expect($database)->toBeString();
    expect(parse_url($database, PHP_URL_PATH))->toBe('/eventhub_test');
    $process = new Process(
        [PHP_BINARY, 'bin/console', 'app:fixtures:install', '--no-interaction'],
        dirname(__DIR__, 2),
        [
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            'DATABASE_URL' => $database,
            'EVENTHUB_INSTALL_FIXTURES' => $enabled,
            'EVENTHUB_FIXTURE_PASSWORD' => $password,
        ],
        timeout: 15,
    );
    $process->run();

    return $process;
}

function fixtureAccountRows(Connection $db): array
{
    return $db->fetchAllAssociative(<<<'SQL'
        SELECT a.id, email_key, display_name, password_hash, employee,
            email_verified_at IS NOT NULL AS verified, active,
            ARRAY(SELECT role FROM public.identity_account_role WHERE account_id = a.id ORDER BY role)::text AS roles
        FROM public.identity_account a
        WHERE email_key IN ('fixture-admin@example.test', 'fixture-employee@example.test',
            'fixture-organizer@example.test', 'fixture-participant@example.test', 'unrelated-fixture-test@example.test')
        ORDER BY email_key
        SQL);
}

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    foreach (fixtureAccountRows($db) as $account) {
        $db->executeStatement('DELETE FROM public.identity_account_role WHERE account_id = ?', [$account['id']]);
        $db->executeStatement('DELETE FROM public.identity_account WHERE id = ?', [$account['id']]);
    }
});

it('installs verified accounts for all four cohorts on a migrated empty database', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect(fixtureAccountRows($db))->toBe([]);
    $process = installIdentityFixtures();
    expect($process->getExitCode())->toBe(0);

    $accounts = fixtureAccountRows($db);
    expect(array_column($accounts, 'email_key'))->toBe([
        'fixture-admin@example.test', 'fixture-employee@example.test',
        'fixture-organizer@example.test', 'fixture-participant@example.test',
    ])->and(array_column($accounts, 'roles'))->toBe([
        '{admin,participant}', '{participant}', '{organizer,participant}', '{participant}',
    ])->and(array_column($accounts, 'employee'))->toBe([false, true, false, false])
        ->and(array_column($accounts, 'verified'))->toBe([true, true, true, true]);
    foreach ($accounts as $account) {
        expect(password_verify('fixture-original-password', $account['password_hash']))->toBeTrue();
    }
});

it('fills a nonempty database and preserves passwords, revoked permissions and unrelated users on repeat', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement(<<<'SQL'
        INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale)
        VALUES ('unrelated-fixture-test@example.test', 'unrelated-fixture-test@example.test', 'Unrelated', 'unchanged', 'ru')
        SQL);
    $unrelated = fixtureAccountRows($db)[0];
    expect(installIdentityFixtures()->getExitCode())->toBe(0);

    $db->executeStatement("UPDATE public.identity_account SET password_hash = ?, display_name = 'Edited organizer' WHERE email_key = 'fixture-organizer@example.test'", [
        password_hash('changed-fixture-password', PASSWORD_ARGON2ID),
    ]);
    $db->executeStatement("DELETE FROM public.identity_account_role WHERE role = 'organizer' AND account_id = (SELECT id FROM public.identity_account WHERE email_key = 'fixture-organizer@example.test')");
    $db->executeStatement("UPDATE public.identity_account SET employee = FALSE WHERE email_key = 'fixture-employee@example.test'");
    $before = fixtureAccountRows($db);

    expect(installIdentityFixtures(password: 'different-initial-password')->getExitCode())->toBe(0)
        ->and(fixtureAccountRows($db))->toBe($before)
        ->and($before)->toHaveCount(5)
        ->and($before[4])->toBe($unrelated);
});

it('rejects a foreign account with a fixture email and rolls back previous fixture writes', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement(<<<'SQL'
        INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale)
        VALUES ('fixture-admin@example.test', 'fixture-admin@example.test', 'Other account', 'unchanged', 'ru')
        SQL);
    $before = fixtureAccountRows($db);

    $process = installIdentityFixtures();
    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain('conflict')
        ->and(fixtureAccountRows($db))->toBe($before);
});

it('does not install any accounts when fixtures are disabled', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);

    expect(installIdentityFixtures('no', '')->getExitCode())->toBe(0)
        ->and(fixtureAccountRows($db))->toBe([]);
});
