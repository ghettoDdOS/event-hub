<?php

declare(strict_types=1);

namespace App\Module\Identity\Service;

use App\Module\Identity\AccountProofPurpose;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

final readonly class ConsumeAccountProof
{
    public function __construct(
        private Connection $connection,
        #[Autowire(service: 'eventhub.identity.password_hasher')] private PasswordHasherInterface $hasher,
    ) {
    }

    public function changePassword(AccountProofPurpose $purpose, #[\SensitiveParameter] string $proof, #[\SensitiveParameter] string $password): bool
    {
        $digest = hash('sha256', $proof);
        $hash = $this->hasher->hash($password);

        return $this->connection->transactional(static function (Connection $db) use ($purpose, $digest, $hash): bool {
            $db->executeStatement("SET LOCAL lock_timeout = '2s'");
            $db->executeStatement("SET LOCAL statement_timeout = '3s'");
            // Serialize credential changes for one account, even with distinct proofs.
            $row = $db->fetchAssociative(<<<'SQL'
                SELECT a.id AS account_id, p.id AS proof_id
                FROM public.identity_proof p JOIN public.identity_account a ON a.id = p.account_id
                WHERE p.digest = decode(?, 'hex') AND p.purpose = ?
                    AND a.active AND (a.email_verified_at IS NOT NULL) = ?
                FOR UPDATE OF a
                SQL, [$digest, $purpose->value, AccountProofPurpose::ResetPassword === $purpose], [2 => ParameterType::BOOLEAN]);
            if (false === $row) {
                return false;
            }
            // Check expiry with a fresh statement timestamp after obtaining the account lock.
            $consumedAt = $db->fetchOne(<<<'SQL'
                UPDATE public.identity_proof SET consumed_at = statement_timestamp()
                WHERE id = ? AND purpose = ? AND consumed_at IS NULL AND expires_at > statement_timestamp()
                RETURNING consumed_at
                SQL, [$row['proof_id'], $purpose->value]);
            if (false === $consumedAt) {
                return false;
            }
            $db->executeStatement(<<<'SQL'
                UPDATE public.identity_account
                SET email_verified_at = COALESCE(email_verified_at, CAST(? AS timestamptz)),
                    password_hash = ?, credential_version = credential_version + 1
                WHERE id = ?
                SQL, [AccountProofPurpose::VerifyEmail === $purpose ? $consumedAt : null, $hash, $row['account_id']]);

            return true;
        });
    }
}
