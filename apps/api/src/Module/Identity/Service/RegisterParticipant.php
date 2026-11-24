<?php

declare(strict_types=1);

namespace App\Module\Identity\Service;

use App\Module\Identity\AccountProofPurpose;
use App\Module\Identity\CanonicalEmail;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

final readonly class RegisterParticipant
{
    public function __construct(
        private Connection $connection,
        #[Autowire(service: 'eventhub.identity.password_hasher')] private PasswordHasherInterface $hasher,
        private AccountProofMail $proofMail,
    ) {
    }

    public function register(string $name, #[\SensitiveParameter] CanonicalEmail $email, #[\SensitiveParameter] string $password, string $locale): void
    {
        $this->proofMail->requireConfigured(AccountProofPurpose::VerifyEmail);
        // Hash before the uniqueness check, outside the database transaction.
        $hash = $this->hasher->hash($password);
        $this->connection->transactional(function (Connection $db) use ($name, $email, $hash, $locale): void {
            $db->executeStatement("SET LOCAL lock_timeout = '2s'");
            $db->executeStatement("SET LOCAL statement_timeout = '3s'");
            $accountId = $db->fetchOne(<<<'SQL'
                INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale)
                VALUES (?, ?, ?, ?, ?)
                ON CONFLICT (email_key) DO NOTHING
                RETURNING id
                SQL, [$email->comparisonKey, $email->deliveryAddress, $name, $hash, $locale]);
            if (false === $accountId) {
                return;
            }
            if (!\is_string($accountId)) {
                throw new \UnexpectedValueException('Missing account identifier.');
            }
            $db->executeStatement("INSERT INTO public.identity_account_role (account_id, role) VALUES (?, 'participant')", [$accountId]);
            $this->proofMail->enqueue(AccountProofPurpose::VerifyEmail, $accountId, $email->deliveryAddress, $locale);
        });
    }
}
