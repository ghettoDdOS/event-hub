<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Process;

function runIdentityOperator(string ...$arguments): Process
{
    $process = new Process([PHP_BINARY, 'bin/console', ...$arguments, '--env=test', '--no-interaction'], dirname(__DIR__, 2), timeout: 10);
    $process->run();

    return $process;
}

function operatorAccount(Connection $db, string $name, bool $verified): string
{
    $email = $name.'@identity-operator.example.test';
    $id = $db->fetchOne(<<<'SQL'
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        VALUES (?, ?, 'Operator fixture', 'fixture', 'en', CASE WHEN ? THEN statement_timestamp() END) RETURNING id
        SQL, [$email, $email, $verified ? 'true' : 'false']);
    $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'participant')", [$id]);

    return $id;
}

afterEach(function (): void {
    $db = self::getContainer()->get(Connection::class);
    if ($db->createSchemaManager()->tablesExist(['operations_audit'])) {
        $db->executeStatement("DELETE FROM operations_audit WHERE target_id IN (
            SELECT id FROM identity_account WHERE email_key LIKE '%@identity-operator.example.test')");
    }
    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id IN (
        SELECT id FROM identity_account WHERE email_key LIKE '%@identity-operator.example.test')");
    $db->executeStatement("DELETE FROM identity_account WHERE email_key LIKE '%@identity-operator.example.test'");
});

it('bootstraps exactly the first administrator from an eligible account and records an operator audit', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $id = operatorAccount($db, 'eligible', true);
    $other = operatorAccount($db, 'other', true);
    $pending = operatorAccount($db, 'pending', false);
    $inactive = operatorAccount($db, 'inactive', true);
    $db->executeStatement('UPDATE identity_account SET active = FALSE WHERE id = ?', [$inactive]);

    expect(runIdentityOperator('app:identity:bootstrap-admin', $pending)->getExitCode())->toBe(1)
        ->and(runIdentityOperator('app:identity:bootstrap-admin', $inactive)->getExitCode())->toBe(1)
        ->and(runIdentityOperator('app:identity:bootstrap-admin', $id)->getExitCode())->toBe(0)
        ->and(runIdentityOperator('app:identity:bootstrap-admin', $other)->getExitCode())->toBe(1);
    expect($db->fetchFirstColumn("SELECT account_id FROM identity_account_role WHERE role = 'admin'"))->toBe([$id]);
    $db->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role = 'admin'", [$id]);
    expect(runIdentityOperator('app:identity:bootstrap-admin', $other)->getExitCode())->toBe(1);
    expect($db->fetchAllAssociative('SELECT actor_account_id, target_id, action, subject, result FROM operations_audit WHERE target_id IN (?, ?, ?, ?)', [$id, $other, $pending, $inactive]))
        ->toBe([['actor_account_id' => null, 'target_id' => $id, 'action' => 'identity.admin.bootstrap', 'subject' => 'admin', 'result' => 'applied']]);
});

it('allows authorized operators to change the employee flag without granting roles', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $first = operatorAccount($db, 'employee', true);
    $second = operatorAccount($db, 'same-domain', true);
    expect(runIdentityOperator('app:identity:set-employee', $first, 'enable')->getExitCode())->toBe(0)
        ->and(runIdentityOperator('app:identity:set-employee', $first, 'enable')->getExitCode())->toBe(0)
        ->and($db->fetchOne('SELECT employee FROM identity_account WHERE id = ?', [$first]))->toBeTrue()
        ->and($db->fetchOne('SELECT employee FROM identity_account WHERE id = ?', [$second]))->toBeFalse()
        ->and($db->fetchFirstColumn('SELECT role FROM identity_account_role WHERE account_id = ?', [$first]))->toBe(['participant'])
        ->and(runIdentityOperator('app:identity:set-employee', $first, 'disable')->getExitCode())->toBe(0)
        ->and($db->fetchOne('SELECT employee FROM identity_account WHERE id = ?', [$first]))->toBeFalse();
    expect($db->fetchFirstColumn('SELECT action FROM operations_audit WHERE target_id = ? ORDER BY id', [$first]))
        ->toBe(['identity.employee.enable', 'identity.employee.disable']);
});
