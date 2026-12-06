<?php

declare(strict_types=1);

use App\Module\Background\BackgroundDiagnostics;
use Doctrine\DBAL\Connection;

it('serializes financial delivery timestamps as UTC instants for the API client', function (): void {
    $connection = $this->createStub(Connection::class);
    $connection->method('fetchAllAssociative')->willReturn([[
        'operator_retry' => false,
        'stage' => 'failure_reported',
        'code' => 'external_outcome_unknown',
        'created_at' => '2026-11-23 12:00:00+03:00',
        'updated_at' => '2026-11-23 09:05:00+00:00',
    ]]);
    $history = new BackgroundDiagnostics($connection)->recentFinancialDeliveries(
        'payment.refund',
        '00000000-0000-4000-8000-000000000001',
    );

    expect($history)->toBe([[
        'mode' => 'original',
        'stage' => 'failure_reported',
        'code' => 'external_outcome_unknown',
        'queuedAt' => '2026-11-23T09:00:00Z',
        'updatedAt' => '2026-11-23T09:05:00Z',
    ]]);
});
