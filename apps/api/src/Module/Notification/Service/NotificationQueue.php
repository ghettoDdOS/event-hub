<?php

declare(strict_types=1);

namespace App\Module\Notification\Service;

use App\Module\Background\Repository\Outbox;
use App\Module\Notification\DTO\Notification;
use Doctrine\DBAL\Connection;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\RfcComplianceException;

final readonly class NotificationQueue
{
    public const string MESSAGE_TYPE = 'notification.send';
    public const int SCHEMA_VERSION = 1;

    public function __construct(private Connection $connection, private Outbox $outbox, private ProofKeys $keys)
    {
    }

    public function requireProofDeliveryKey(): void
    {
        $this->keys->requireActive();
    }

    public function enqueue(#[\SensitiveParameter] Notification $notification): string
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Notification enqueue requires the business transaction.');
        }
        try {
            new Address($notification->recipient);
        } catch (RfcComplianceException) {
            throw new \InvalidArgumentException('Invalid notification recipient.');
        }

        $identity = ['cause' => $notification->cause, 'recipient' => $notification->recipient, 'kind' => $notification->kind];
        $expiresAt = $notification->proof?->expiresAt;
        $proof = null === $notification->proof ? null : $this->keys->seal(
            $notification->proof->url,
            self::proofContext($identity['cause'], $identity['recipient'], $identity['kind'], $notification->proof->expiresAt),
        );

        return $this->connection->transactional(function () use ($identity, $notification, $proof, $expiresAt): string {
            $id = $this->connection->fetchOne(<<<'SQL'
                INSERT INTO public.notification_delivery (
                    cause, recipient, kind, locale, template_version, subject, body,
                    proof_ciphertext, proof_key_id, proof_expires_at
                ) VALUES (
                    :cause, :recipient, :kind, :locale, :version, :subject, :body,
                    decode(:ciphertext, 'hex'), :key_id, :expiry
                )
                ON CONFLICT (cause, recipient, kind) DO NOTHING
                RETURNING id
                SQL, $identity + [
                'locale' => $notification->locale,
                'version' => $notification->templateVersion,
                'subject' => $notification->subject,
                'body' => $notification->body,
                'ciphertext' => $proof['ciphertext'] ?? null,
                'key_id' => $proof['key_id'] ?? null,
                'expiry' => $expiresAt?->format('Y-m-d H:i:s.uP'),
            ]);
            if (\is_string($id)) {
                $this->outbox->append(self::MESSAGE_TYPE.':'.$id, self::MESSAGE_TYPE, self::SCHEMA_VERSION, $id);

                return $id;
            }
            $existing = $this->connection->fetchOne(
                'SELECT id FROM public.notification_delivery WHERE cause = :cause AND recipient = :recipient AND kind = :kind',
                $identity,
            );

            return \is_string($existing) ? $existing : throw new \UnexpectedValueException('Missing notification identifier.');
        });
    }

    public static function proofContext(string $cause, string $recipient, string $kind, \DateTimeImmutable $expiry): string
    {
        return json_encode(['eventhub.notification.proof.v1', $cause, $recipient, $kind, $expiry->format('U.u')], \JSON_THROW_ON_ERROR);
    }
}
