<?php

declare(strict_types=1);

namespace App\Module\Notification\Service;

use App\Module\Background\DTO\BackgroundMessage;
use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryError;
use App\Module\Background\Repository\Delivery;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;

final readonly class NotificationSender
{
    public const string QUEUE = 'notification';
    private Address $from;

    public function __construct(
        private Connection $connection,
        private Delivery $delivery,
        private ProofKeys $keys,
        private TransportInterface $smtp,
        private RequestStack $requests,
        string $from,
    ) {
        try {
            $this->from = new Address($from);
        } catch (RfcComplianceException) {
            throw new \InvalidArgumentException('Invalid notification sender address.');
        }
    }

    /** @return array<string, \Closure(BackgroundMessage, DeliveryClaim): ?DeliveryError> */
    public function handlers(): array
    {
        return [NotificationQueue::MESSAGE_TYPE.':'.NotificationQueue::SCHEMA_VERSION => $this->send(...)];
    }

    public function send(BackgroundMessage $message, DeliveryClaim $claim): ?DeliveryError
    {
        if (null !== $this->requests->getMainRequest() || \PHP_SESSION_ACTIVE === session_status() || $this->connection->isTransactionActive()) {
            throw new \LogicException('SMTP delivery requires a session-free worker outside a business transaction.');
        }
        if (self::QUEUE !== $claim->consumer || $claim->intentId !== $message->intentId
            || NotificationQueue::MESSAGE_TYPE !== $message->type || NotificationQueue::SCHEMA_VERSION !== $message->schemaVersion) {
            return DeliveryError::Permanent;
        }
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT cause, recipient, kind, locale, stage, subject, body, proof_key_id, proof_expires_at,
                encode(proof_ciphertext, 'hex') AS ciphertext,
                proof_expires_at <= statement_timestamp() AS proof_expired
            FROM public.notification_delivery WHERE id = ?
            SQL, [$message->referenceId]);
        if (false === $row) {
            return DeliveryError::Permanent;
        }
        if (\in_array($row['stage'], ['sent', 'expired'], true)) {
            $this->finish($claim, $message->referenceId, (string) $row['stage']);

            return null;
        }
        if ('pending' !== $row['stage'] || !\is_string($row['subject']) || !\is_string($row['body'])
            || !\is_string($row['recipient']) || !\is_string($row['locale'])) {
            return DeliveryError::Permanent;
        }

        $body = $row['body'];
        if (\is_string($row['proof_expires_at'])) {
            $expiry = new \DateTimeImmutable($row['proof_expires_at']);
            if (true === $row['proof_expired']) {
                $this->finish($claim, $message->referenceId, 'expired');

                return null;
            }
            if (!\is_string($row['proof_key_id']) || !\is_string($row['cause']) || !\is_string($row['kind'])
                || !\is_string($row['ciphertext']) || !ctype_xdigit($row['ciphertext']) || 0 !== \strlen($row['ciphertext']) % 2) {
                return DeliveryError::Permanent;
            }
            if (!$this->keys->contains($row['proof_key_id'])) {
                return DeliveryError::Retryable;
            }
            $context = NotificationQueue::proofContext($row['cause'], $row['recipient'], $row['kind'], $expiry);
            $link = $this->keys->open($row['proof_key_id'], (string) hex2bin($row['ciphertext']), $context);
            if (false === $link) {
                return DeliveryError::Permanent;
            }
            $body .= "\n\n".$link;
        }
        if (!$this->delivery->ownsClaim($claim)) {
            return null;
        }

        try {
            $mail = (new Email())->from($this->from)->to(new Address($row['recipient']))->subject($row['subject'])->text($body);
            $mail->getHeaders()->addTextHeader('Content-Language', $row['locale']);
            if (null === $this->smtp->send($mail)) {
                return DeliveryError::OutcomeUnknown;
            }
        } catch (TransportExceptionInterface) {
            // The server may have accepted DATA before the reply was lost. Never log the SMTP exception/debug.
            return DeliveryError::OutcomeUnknown;
        } catch (RfcComplianceException) {
            return DeliveryError::Permanent;
        }

        $this->finish($claim, $message->referenceId, 'sent');

        return null;
    }

    private function finish(DeliveryClaim $claim, string $notificationId, string $stage): void
    {
        $this->connection->transactional(function () use ($claim, $notificationId, $stage): void {
            $this->delivery->complete($claim, function () use ($notificationId, $stage): void {
                $this->connection->executeStatement(<<<'SQL'
                    UPDATE public.notification_delivery
                    SET stage = :stage, updated_at = clock_timestamp(),
                        proof_ciphertext = NULL, proof_key_id = NULL, proof_expires_at = NULL
                    WHERE id = :id AND stage = 'pending'
                    SQL, ['stage' => $stage, 'id' => $notificationId]);
            });
        });
    }
}
