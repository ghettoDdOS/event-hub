<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

final class ParticipantCsvFixture
{
    public const string EVENT = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    public static function seed(Connection $db, int $count, ?string $owner = null): void
    {
        $owner ??= $db->fetchOne(<<<'SQL'
            INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale)
            VALUES ('csv-snapshot@example.test', 'csv-snapshot@example.test', 'CSV fixture', 'fixture-hash', 'en')
            RETURNING id
            SQL);
        $db->executeStatement(<<<'SQL'
            INSERT INTO booking_order
                (id, event_id, owner_id, status, currency, unit_price_minor, total_minor, participant_count,
                 content_generation, event_starts_at, created_at, hold_expires_at, confirmed_at)
            SELECT ('10000000-0000-4000-8000-' || lpad(n::text, 12, '0'))::uuid,
                ?, ?, 'confirmed', 'RUB', 100, 100, 1, 1, '2026-12-10T12:00:00Z',
                '2026-11-30T12:00:00Z', '2026-11-30T12:15:00Z', '2026-11-30T12:05:00Z'
            FROM generate_series(1, CAST(? AS integer)) n
            SQL, [self::EVENT, $owner, $count]);
        $db->executeStatement(<<<'SQL'
            INSERT INTO booking_registration
                (id, order_id, event_id, email_key, delivery_email, display_name, locale,
                 status, unit_price_minor, created_at, confirmed_at)
            SELECT ('00000000-0000-4000-8000-' || lpad(n::text, 12, '0'))::uuid,
                ('10000000-0000-4000-8000-' || lpad(n::text, 12, '0'))::uuid,
                ?, 'person-' || n || '@example.test', 'person-' || n || '@example.test', 'Person ' || n,
                'en', 'confirmed', 100, '2026-11-30T12:00:00Z', '2026-11-30T12:05:00Z'
            FROM generate_series(1, CAST(? AS integer)) n
            SQL, [self::EVENT, $count]);
    }
}
