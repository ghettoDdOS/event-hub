<?php

declare(strict_types=1);

namespace App\Module\Identity\Service;

use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\ManagedRole;
use App\Module\Identity\RoleChangeResult;
use App\Module\Operations\OperationsAudit;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class AccountPermissions
{
    private const string BOOTSTRAP_ACTION = 'identity.admin.bootstrap';

    public function __construct(private Connection $db, private OperationsAudit $audit)
    {
    }

    public function changeRole(AccountPrincipal $actor, string $target, ManagedRole $role, bool $grant, string $requestId): RoleChangeResult
    {
        return $this->db->transactional(function (Connection $db) use ($actor, $target, $role, $grant, $requestId): RoleChangeResult {
            self::boundWait($db);
            // The target's lock also covers future actions it takes as an admin.
            $accounts = $db->fetchAllAssociativeIndexed(<<<'SQL'
                SELECT id, active, email_verified_at IS NOT NULL AS verified, credential_version
                FROM public.identity_account WHERE id IN (?, ?)
                ORDER BY id FOR UPDATE
                SQL, [$actor->id, $target]);
            $current = $accounts[$actor->id] ?? null;
            if (null === $current || true !== $current['active'] || $actor->credentialVersion !== $current['credential_version']
                || !$this->hasRole($actor->id, ManagedRole::Admin)) {
                return RoleChangeResult::Forbidden;
            }
            $account = $accounts[$target] ?? null;
            if (null === $account) {
                return RoleChangeResult::MissingAccount;
            }
            if ($grant && (true !== $account['active'] || true !== $account['verified'])) {
                return RoleChangeResult::IneligibleAccount;
            }
            $alreadyGranted = $this->hasRole($target, $role);
            if ($grant === $alreadyGranted) {
                return RoleChangeResult::Accepted;
            }
            if ($grant && $actor->id === $target) {
                return RoleChangeResult::Forbidden;
            }

            if ($grant) {
                $this->grant($target, $role);
            } else {
                $db->executeStatement('DELETE FROM public.identity_account_role WHERE account_id = ? AND role = ?', [$target, $role->value]);
            }
            $this->audit->append($actor->id, $target, $grant ? 'identity.role.grant' : 'identity.role.revoke', $role->value, 'applied', $requestId);

            return RoleChangeResult::Accepted;
        });
    }

    public function bootstrapAdmin(string $target): bool
    {
        return $this->db->transactional(function (Connection $db) use ($target): bool {
            self::boundWait($db);
            // Serialize bootstrap even when there are no administrators or audit rows yet.
            $db->fetchOne('SELECT pg_advisory_xact_lock(1163285065, 1)');
            if (true === $db->fetchOne(<<<'SQL'
                SELECT EXISTS (SELECT FROM public.identity_account_role WHERE role = 'admin')
                    OR EXISTS (SELECT FROM public.operations_audit WHERE action = ?)
                SQL, [self::BOOTSTRAP_ACTION])) {
                return false;
            }
            $account = $db->fetchOne(<<<'SQL'
                SELECT id FROM public.identity_account
                WHERE id = ? AND active AND email_verified_at IS NOT NULL FOR UPDATE
                SQL, [$target]);
            if (false === $account) {
                return false;
            }
            $this->grant($target, ManagedRole::Admin);
            $this->audit->append(null, $target, self::BOOTSTRAP_ACTION, 'admin', 'applied', bin2hex(random_bytes(16)));

            return true;
        });
    }

    public function setEmployee(string $target, bool $enabled): bool
    {
        return $this->db->transactional(function (Connection $db) use ($target, $enabled): bool {
            self::boundWait($db);
            $present = $db->fetchOne('SELECT employee FROM public.identity_account WHERE id = ? FOR UPDATE', [$target]);
            if (!\is_bool($present)) {
                return false;
            }
            if ($present !== $enabled) {
                $db->executeStatement('UPDATE public.identity_account SET employee = ? WHERE id = ?', [$enabled, $target], [ParameterType::BOOLEAN]);
                $this->audit->append(null, $target, $enabled ? 'identity.employee.enable' : 'identity.employee.disable', 'employee', 'applied', bin2hex(random_bytes(16)));
            }

            return true;
        });
    }

    private function hasRole(string $account, ManagedRole $role): bool
    {
        return false !== $this->db->fetchOne('SELECT 1 FROM public.identity_account_role WHERE account_id = ? AND role = ?', [$account, $role->value]);
    }

    private function grant(string $account, ManagedRole $role): void
    {
        $this->db->executeStatement('INSERT INTO public.identity_account_role (account_id, role) VALUES (?, ?)', [$account, $role->value]);
    }

    private static function boundWait(Connection $db): void
    {
        $db->executeStatement("SET LOCAL lock_timeout = '2s'");
        $db->executeStatement("SET LOCAL statement_timeout = '3s'");
    }
}
