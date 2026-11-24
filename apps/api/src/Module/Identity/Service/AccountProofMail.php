<?php

declare(strict_types=1);

namespace App\Module\Identity\Service;

use App\Module\Identity\AccountProofPurpose;
use App\Module\Identity\CanonicalEmail;
use App\Module\Notification\DTO\Notification;
use App\Module\Notification\DTO\ProofLink;
use App\Module\Notification\Service\NotificationQueue;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AccountProofMail
{
    public function __construct(
        private Connection $connection,
        private NotificationQueue $notifications,
        #[Autowire('%env(WEB_ORIGIN)%')] private string $webOrigin,
        #[Autowire('%env(int:default:identity.default_verification_ttl:IDENTITY_VERIFICATION_TTL)%')] private int $verificationLifetime,
        #[Autowire('%env(int:default:identity.default_reset_ttl:IDENTITY_RESET_TTL)%')] private int $resetLifetime,
    ) {
    }

    public function requireConfigured(AccountProofPurpose $purpose): void
    {
        $lifetime = $this->lifetime($purpose);
        if ($lifetime < 1 || $lifetime > 86_400) {
            throw new \LogicException('Invalid account proof lifetime.');
        }
        if (false === filter_var($this->webOrigin, \FILTER_VALIDATE_URL)
            || 1 !== preg_match('~\Ahttps://[^/?#@]+/?\z~D', $this->webOrigin)) {
            throw new \LogicException('An HTTPS Web origin is required for account proof mail.');
        }
        $this->notifications->requireProofDeliveryKey();
    }

    public function request(AccountProofPurpose $purpose, #[\SensitiveParameter] CanonicalEmail $email, string $locale): void
    {
        $this->requireConfigured($purpose);
        $this->connection->transactional(function (Connection $db) use ($purpose, $email, $locale): void {
            $db->executeStatement("SET LOCAL lock_timeout = '2s'");
            $db->executeStatement("SET LOCAL statement_timeout = '3s'");
            $row = $db->fetchAssociative(<<<'SQL'
                SELECT id, delivery_email FROM public.identity_account
                WHERE email_key = ? AND active AND (email_verified_at IS NOT NULL) = ?
                FOR UPDATE
                SQL, [$email->comparisonKey, AccountProofPurpose::ResetPassword === $purpose], [1 => ParameterType::BOOLEAN]);
            if (false === $row) {
                return;
            }
            if (!\is_string($row['id']) || !\is_string($row['delivery_email'])) {
                throw new \UnexpectedValueException('Invalid proof delivery account.');
            }
            $this->enqueue($purpose, $row['id'], $row['delivery_email'], $locale);
        });
    }

    public function enqueue(AccountProofPurpose $purpose, string $accountId, #[\SensitiveParameter] string $recipient, string $locale): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Proof delivery requires the Identity transaction.');
        }
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $row = $this->connection->fetchAssociative(<<<'SQL'
            INSERT INTO public.identity_proof (account_id, purpose, digest, expires_at)
            VALUES (?, ?, decode(?, 'hex'), statement_timestamp() + make_interval(secs => ?))
            RETURNING id, expires_at
            SQL, [$accountId, $purpose->value, hash('sha256', $secret), $this->lifetime($purpose)], [3 => ParameterType::INTEGER]);
        if (false === $row || !\is_string($row['id']) || !\is_string($row['expires_at'])) {
            throw new \UnexpectedValueException('Missing account proof identifier or expiry.');
        }
        [$path, $version] = match ($purpose) {
            AccountProofPurpose::VerifyEmail => ['verify-email', 2],
            AccountProofPurpose::ResetPassword => ['reset-password', 1],
        };
        [$subject, $body] = match ([$purpose, $locale]) {
            [AccountProofPurpose::VerifyEmail, 'ru'] => ['Подтвердите адрес электронной почты EventHub', 'Перейдите по ссылке и задайте новый пароль, чтобы подтвердить адрес. Если вы не регистрировались в EventHub, проигнорируйте письмо.'],
            [AccountProofPurpose::VerifyEmail, 'en'] => ['Confirm your EventHub email address', 'Open the link and choose a new password to confirm your email address. If you did not register with EventHub, ignore this email.'],
            [AccountProofPurpose::ResetPassword, 'ru'] => ['Восстановление пароля EventHub', 'Перейдите по ссылке и задайте новый пароль. Если вы не запрашивали восстановление, проигнорируйте письмо.'],
            [AccountProofPurpose::ResetPassword, 'en'] => ['Reset your EventHub password', 'Open the link and choose a new password. If you did not request a password reset, ignore this email.'],
            default => throw new \LogicException('Unsupported account proof locale.'),
        };

        // A fragment stays out of HTTP requests and proxy logs; Web submits it by POST.
        $link = rtrim($this->webOrigin, '/').'/'.$locale.'/'.$path.'#proof='.$secret;
        $this->notifications->enqueue(new Notification(
            'identity-proof:'.$row['id'], $recipient, 'identity.'.$purpose->value, $locale, $version, $subject, $body,
            new ProofLink($link, new \DateTimeImmutable($row['expires_at'])),
        ));
    }

    private function lifetime(AccountProofPurpose $purpose): int
    {
        return match ($purpose) {
            AccountProofPurpose::VerifyEmail => $this->verificationLifetime,
            AccountProofPurpose::ResetPassword => $this->resetLifetime,
        };
    }
}
