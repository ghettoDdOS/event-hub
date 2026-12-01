<?php

declare(strict_types=1);

namespace App\Module\Identity\Service;

use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\CanonicalEmail;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

final readonly class AccountAccess
{
    // Public dummy hash with the same parameters as the registration hasher.
    private const string DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$cGh2alhldHB4RmZuYllrWQ$ExbCiVMFOZQyjmtSgvQSSI4JjI+FQa+JXOYxi2x7SkY';

    public function __construct(
        private Connection $db,
        #[Autowire(service: 'eventhub.identity.password_hasher')] private PasswordHasherInterface $hasher,
    ) {
    }

    public function authenticate(#[\SensitiveParameter] CanonicalEmail $email, #[\SensitiveParameter] string $password): ?AccountPrincipal
    {
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT id, credential_version, password_hash
            FROM public.identity_account WHERE email_key = ? AND active
            SQL, [$email->comparisonKey]);
        $hash = false !== $row && \is_string($row['password_hash']) ? $row['password_hash'] : self::DUMMY_HASH;
        if (!$this->hasher->verify($hash, $password) || false === $row
            || !\is_string($row['id']) || !\is_int($row['credential_version'])) {
            return null;
        }

        // Do not issue a principal if activation or reset changed credentials during hashing.
        return $this->current($row['id'], $row['credential_version']);
    }

    public function current(string $id, int $credentialVersion): ?AccountPrincipal
    {
        if ('' === $id) {
            return null;
        }
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT a.display_name, a.email_verified_at IS NOT NULL AS verified, a.employee,
                bool_or(r.role = 'participant') AS participant, bool_or(r.role = 'organizer') AS organizer,
                bool_or(r.role = 'admin') AS admin
            FROM public.identity_account a JOIN public.identity_account_role r ON r.account_id = a.id
            WHERE a.id = ? AND a.credential_version = ? AND a.active
            GROUP BY a.id
            SQL, [$id, $credentialVersion]);
        if (false === $row || !\is_string($row['display_name']) || !\is_bool($row['verified']) || !\is_bool($row['employee'])) {
            return null;
        }
        $roles = [];
        foreach (['participant', 'organizer', 'admin'] as $role) {
            if (true === $row[$role]) {
                $roles[] = $role;
            }
        }

        return [] === $roles ? null : new AccountPrincipal($id, $credentialVersion, $row['display_name'], $row['verified'], $roles, $row['employee']);
    }

    /** @return array{verifiedEmailKey: ?string}|null */
    public function currentEmailIdentity(AccountPrincipal $principal): ?array
    {
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT CASE WHEN a.email_verified_at IS NOT NULL THEN a.email_key END AS verified_email_key
            FROM public.identity_account a
            WHERE a.id = ? AND a.credential_version = ? AND a.active
                AND EXISTS (SELECT FROM public.identity_account_role r WHERE r.account_id = a.id)
            SQL, [$principal->id, $principal->credentialVersion]);
        if (false === $row) {
            return null;
        }
        $key = $row['verified_email_key'];
        if (null !== $key && !\is_string($key)) {
            throw new \UnexpectedValueException('Invalid verified address key.');
        }

        return ['verifiedEmailKey' => $key];
    }

    public function currentDeliveryAddress(AccountPrincipal $principal): ?string
    {
        $value = $this->db->fetchOne(<<<'SQL'
            SELECT a.delivery_email FROM public.identity_account a
            WHERE a.id = ? AND a.credential_version = ? AND a.active
                AND EXISTS (SELECT FROM public.identity_account_role r WHERE r.account_id = a.id)
            SQL, [$principal->id, $principal->credentialVersion]);

        return \is_string($value) ? $value : null;
    }

    /** @return array{emailVerified: bool, locale: 'ru'|'en', emailKey: string, deliveryEmail: string}|null */
    public function lockCurrentAccount(AccountPrincipal $principal): ?array
    {
        if (!$this->db->isTransactionActive()) {
            throw new \LogicException('The caller must own the account lock transaction.');
        }

        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT locale, email_key, delivery_email FROM public.identity_account
            WHERE id = ? AND credential_version = ? AND active FOR UPDATE
            SQL, [$principal->id, $principal->credentialVersion]);
        if (false === $row) {
            return null;
        }
        if (!\is_string($row['email_key']) || !\is_string($row['delivery_email'])) {
            throw new \UnexpectedValueException('Invalid account email identity.');
        }
        $current = $this->current($principal->id, $principal->credentialVersion);

        return null === $current ? null : [
            'emailVerified' => $current->toArray()['emailVerified'],
            'locale' => 'en' === $row['locale'] ? 'en' : 'ru',
            'emailKey' => $row['email_key'],
            'deliveryEmail' => $row['delivery_email'],
        ];
    }

    /**
     * @param non-empty-list<string> $keys
     *
     * @return array<string, 'ru'|'en'>
     */
    public function deliveryLocales(array $keys): array
    {
        if (\count($keys) > 3) {
            throw new \InvalidArgumentException('Too many notification recipients.');
        }
        $rows = $this->db->fetchAllAssociative('SELECT email_key, locale FROM public.identity_account WHERE active AND email_key IN ('
            .implode(',', array_fill(0, \count($keys), '?')).')', $keys);
        $locales = [];
        foreach ($rows as $row) {
            if (!\is_string($row['email_key']) || !\in_array($row['locale'], ['ru', 'en'], true)) {
                throw new \UnexpectedValueException('Invalid account notification locale.');
            }
            $locales[$row['email_key']] = $row['locale'];
        }

        return $locales;
    }

    /** @return array{emailKey: string, address: string, locale: 'ru'|'en'}|null */
    public function notificationContact(string $accountId): ?array
    {
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT email_key, delivery_email, locale FROM public.identity_account
            WHERE id = ? AND email_verified_at IS NOT NULL
            SQL, [$accountId]);
        if (false === $row) {
            return null;
        }
        if (!\is_string($row['email_key']) || !\is_string($row['delivery_email']) || !\in_array($row['locale'], ['ru', 'en'], true)) {
            throw new \UnexpectedValueException('Invalid notification contact.');
        }

        return ['emailKey' => $row['email_key'], 'address' => $row['delivery_email'], 'locale' => $row['locale']];
    }
}
