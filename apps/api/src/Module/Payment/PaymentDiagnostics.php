<?php

declare(strict_types=1);

namespace App\Module\Payment;

use Doctrine\DBAL\Connection;

final readonly class PaymentDiagnostics
{
    public function __construct(private Connection $db)
    {
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $row = $this->db->fetchAssociative(<<<'SQL'
            SELECT (SELECT count(*) FROM public.payment_creation WHERE stage = 'started') AS "unresolvedPayments",
                   (SELECT count(*) FROM public.payment_creation WHERE stage = 'verified' AND provider_status = 'pending') AS "pendingPayments",
                   (SELECT count(*) FROM public.payment_refund WHERE stage = 'started') AS "unresolvedRefunds"
            SQL);

        return false === $row ? throw new \UnexpectedValueException('Missing payment diagnostics.') : $row;
    }

    /** @return array{kind: 'payment.create'|'payment.refund', stage: string}|null */
    public function operation(string $id): ?array
    {
        $stage = $this->db->fetchOne('SELECT stage FROM public.payment_creation WHERE id = ?', [$id]);
        if (\is_string($stage)) {
            return ['kind' => 'payment.create', 'stage' => $stage];
        }
        $stage = $this->db->fetchOne('SELECT stage FROM public.payment_refund WHERE id = ?', [$id]);

        return \is_string($stage) ? ['kind' => 'payment.refund', 'stage' => $stage] : null;
    }
}
