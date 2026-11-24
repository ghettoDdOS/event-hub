<?php

declare(strict_types=1);

namespace App\Module\Payment\Service;

use App\Module\Background\Repository\Outbox;
use Doctrine\DBAL\Connection;

final readonly class GatewayInbox
{
    public function __construct(private Connection $db, private Outbox $outbox)
    {
    }

    public function accept(string $eventId, string $eventType, #[\SensitiveParameter] string $body): bool
    {
        if ($this->db->isTransactionActive()) {
            throw new \LogicException('Gateway acknowledgement requires an independent commit.');
        }

        return $this->db->transactional(function () use ($eventId, $eventType, $body): bool {
            $this->db->executeStatement("SET LOCAL lock_timeout = '1s'");
            $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");
            $inserted = $this->db->executeStatement(<<<'SQL'
                INSERT INTO public.payment_gateway_inbox (event_id, event_type, raw_body, body_hash)
                VALUES (?, ?, convert_to(?, 'UTF8'), decode(?, 'hex'))
                ON CONFLICT (event_id) DO NOTHING
                SQL, [$eventId, $eventType, $body, hash('sha256', $body)]);
            if (0 === $inserted) {
                return true === $this->db->fetchOne(
                    "SELECT raw_body = convert_to(?, 'UTF8') FROM public.payment_gateway_inbox WHERE event_id = ?",
                    [$body, $eventId],
                );
            }
            $this->outbox->append('gateway-event:'.$eventId, 'payment.gateway_event', 1, $eventId);

            return true;
        });
    }
}
