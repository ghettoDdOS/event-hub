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
}
