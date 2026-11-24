<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261124100000;
use DoctrineMigrations\Version20261124160000;
use Psr\Log\NullLogger;

$event = 'f84ffeab-9755-4a90-832b-44b013ca7fc6';
$otherEvent = '8d01e3b5-5c17-4576-a10d-275ce94d5a64';
$tables = ['booking_order', 'booking_registration', 'booking_registration_period', 'command_receipt'];
$owner = static fn (Connection $db): string => (string) $db->fetchOne(<<<'SQL'
    INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale)
    VALUES ('booking-schema@example.test', 'booking-schema@example.test', 'Owner', 'fixture-hash', 'ru')
    RETURNING id
    SQL);
$order = static fn (
    Connection $db,
    string $eventId,
    string $ownerId,
    int $unit = 0,
    int $total = 0,
    int $count = 1,
    string $currency = 'RUB',
    int $holdSeconds = 900,
): string => (string) $db->fetchOne(<<<'SQL'
    INSERT INTO public.booking_order (
        event_id, owner_id, status, currency, unit_price_minor, total_minor, participant_count,
        content_generation, event_starts_at, created_at, hold_expires_at, confirmed_at
    )
    SELECT ?, ?, CASE WHEN terms.unit > 0 THEN 'held' ELSE 'confirmed' END,
        ?, terms.unit, ?, ?, 9, CURRENT_TIMESTAMP + INTERVAL '1 day', CURRENT_TIMESTAMP,
        CASE WHEN terms.unit > 0 THEN CURRENT_TIMESTAMP + make_interval(secs => ?) END,
        CASE WHEN terms.unit = 0 THEN CURRENT_TIMESTAMP END
    FROM (SELECT CAST(? AS BIGINT) AS unit) AS terms
    RETURNING id
    SQL, [$eventId, $ownerId, $currency, $total, $count, $holdSeconds, $unit]);
$registration = static fn (
    Connection $db,
    string $orderId,
    string $eventId,
    string $emailKey,
    int $unit = 0,
    string $status = 'confirmed',
): string => (string) $db->fetchOne(<<<'SQL'
    INSERT INTO public.booking_registration (
        order_id, event_id, email_key, delivery_email, display_name, locale, status,
        unit_price_minor, created_at, confirmed_at, cancelled_at
    )
    SELECT ?, ?, ?, 'Colleague@example.test', 'Colleague', 'en', terms.status, ?, CURRENT_TIMESTAMP,
        CASE WHEN terms.status IN ('confirmed', 'cancelled') THEN CURRENT_TIMESTAMP END,
        CASE WHEN terms.status = 'cancelled' THEN CURRENT_TIMESTAMP END
    FROM (SELECT CAST(? AS TEXT) AS status) AS terms
    RETURNING id
    SQL, [$orderId, $eventId, $emailKey, $unit, $status]);
$period = static fn (Connection $db, string $registrationId, string $eventId, int $generation = 9): int => (int) $db->fetchOne(<<<'SQL'
    INSERT INTO public.booking_registration_period (registration_id, event_id, source, start_generation, started_at)
    VALUES (?, ?, 'cms-content', ?, CURRENT_TIMESTAMP)
    RETURNING id
    SQL, [$registrationId, $eventId, $generation]);
$receipt = static fn (Connection $db, string $ownerId, string $orderId, string $key = 'Intent.1', string $operation = 'booking.create'): int|string => $db->executeStatement(<<<'SQL'
    INSERT INTO public.command_receipt (actor_id, operation, idempotency_key, request_digest, result_id, result_status)
    VALUES (?, ?, ?, decode(repeat('ab', 32), 'hex'), ?, 201)
    SQL, [$ownerId, $operation, $key, $orderId]);

it('recreates the empty cancellation schema but preserves an accepted cancellation', function () use ($owner, $order, $event): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $apply = static function (bool $up) use ($db): void {
        $migration = new Version20261124160000($db, new NullLogger());
        $up ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    };
    $db->beginTransaction();
    try {
        $tables = ['booking_cancellation', 'booking_cancellation_registration'];
        expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
        $apply(false);
        expect($db->createSchemaManager()->tablesExist($tables))->toBeFalse();
        $apply(true);
        expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
        $db->executeStatement(<<<'SQL'
            INSERT INTO public.booking_cancellation (id, order_id, cancelled_at, refund_decision)
            VALUES (gen_random_uuid(), ?, CURRENT_TIMESTAMP, 'notApplicable')
            SQL, [$order($db, $event, $owner($db))]);
        expect(fn () => $db->transactional(static fn () => $apply(false)))->toThrow(DriverException::class, 'Cancellation history exists')
            ->and($db->fetchOne('SELECT count(*) FROM public.booking_cancellation'))->toBe(1);
    } finally {
        $db->rollBack();
    }
});

it('adds four Booking tables without depending on the Content storage schema', function () use ($tables, $owner, $order, $event): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
    $db->beginTransaction();

    try {
        expect($order($db, $event, $owner($db)))->not->toBeEmpty();
    } finally {
        $db->rollBack();
    }
});

it('keeps fixed RUB integer totals and an exact 900-second paid hold at the database boundary', function () use ($tables, $owner, $order, $event): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
    $db->beginTransaction();

    try {
        $id = $owner($db);
        $atLimit = $order($db, $event, $id, 33333333333, 99999999999, 3);
        expect($db->fetchAssociative(<<<'SQL'
            SELECT total_minor, EXTRACT(EPOCH FROM hold_expires_at - created_at)::INT AS hold_seconds
            FROM public.booking_order WHERE id = ?
            SQL, [$atLimit]))->toBe(['total_minor' => 99999999999, 'hold_seconds' => 900]);
        foreach ([
            [33333333334, 100000000002, 3, 'RUB', 900],
            [100, 99, 1, 'RUB', 900],
            [-1, -1, 1, 'RUB', 900],
            [0, 0, 0, 'RUB', 900],
            [0, 0, 4, 'RUB', 900],
            [100, 100, 1, 'USD', 900],
            [100, 100, 1, 'RUB', 901],
        ] as [$unit, $total, $count, $currency, $holdSeconds]) {
            expect(fn () => $db->transactional(static fn () => $order($db, $event, $id, $unit, $total, $count, $currency, $holdSeconds)))
                ->toThrow(DriverException::class, 'violates check constraint');
        }
        expect(fn () => $db->transactional(static fn () => $order($db, $event, $event)))
            ->toThrow(ForeignKeyConstraintViolationException::class);
    } finally {
        $db->rollBack();
    }
});

it('keeps registration in its order event and preserves unique active e-mail across orders', function () use ($tables, $owner, $order, $registration, $event, $otherEvent): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
    $db->beginTransaction();

    try {
        $id = $owner($db);
        $first = $order($db, $event, $id, 100, 100);
        $second = $order($db, $event, $id);
        $third = $order($db, $otherEvent, $id);
        $email = 'colleague@example.test';
        $held = $registration($db, $first, $event, $email, 100, 'held');
        expect(fn () => $db->transactional(static fn () => $registration($db, $second, $event, $email)))
            ->toThrow(UniqueConstraintViolationException::class);
        expect(fn () => $db->transactional(static fn () => $registration($db, $second, $otherEvent, $email)))
            ->toThrow(ForeignKeyConstraintViolationException::class);
        expect(fn () => $db->transactional(static fn () => $registration($db, $first, $event, 'second@example.test')))
            ->toThrow(ForeignKeyConstraintViolationException::class);
        expect($registration($db, $third, $otherEvent, $email))->not->toBeEmpty();

        $db->executeStatement("UPDATE public.booking_registration SET status = 'expired', expired_at = CURRENT_TIMESTAMP WHERE id = ?", [$held]);
        $confirmed = $registration($db, $second, $event, $email);
        expect($confirmed)->not->toBe($held);
        expect(fn () => $db->transactional(static fn () => $registration($db, $first, $event, $email, 100, 'held')))
            ->toThrow(UniqueConstraintViolationException::class);
        expect($db->fetchOne('SELECT status FROM public.booking_registration WHERE id = ?', [$held]))->toBe('expired');
        expect(fn () => $db->transactional(static fn () => $db->delete('public.booking_order', ['id' => $first])))
            ->toThrow(ForeignKeyConstraintViolationException::class);
    } finally {
        $db->rollBack();
    }
});

it('retains periods across release and reopening, with one open period and ordered generations', function () use ($tables, $owner, $order, $registration, $period, $event, $otherEvent): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
    $db->beginTransaction();

    try {
        $orderId = $order($db, $event, $owner($db));
        $id = $registration($db, $orderId, $event, 'colleague@example.test');
        $first = $period($db, $id, $event);
        expect(fn () => $db->transactional(static fn () => $period($db, $id, $event)))
            ->toThrow(UniqueConstraintViolationException::class);
        expect(fn () => $db->transactional(static fn () => $db->executeStatement(
            'UPDATE public.booking_registration_period SET event_id = ? WHERE id = ?', [$otherEvent, $first],
        )))->toThrow(ForeignKeyConstraintViolationException::class);
        expect(fn () => $db->transactional(static fn () => $db->executeStatement(
            'UPDATE public.booking_registration_period SET end_generation = 8, ended_at = CURRENT_TIMESTAMP WHERE id = ?', [$first],
        )))->toThrow(DriverException::class, 'violates check constraint');
        expect(fn () => $db->transactional(static fn () => $db->executeStatement(
            'UPDATE public.booking_registration_period SET end_generation = 10 WHERE id = ?', [$first],
        )))->toThrow(DriverException::class, 'violates check constraint');

        $db->executeStatement('UPDATE public.booking_registration_period SET end_generation = 10, ended_at = CURRENT_TIMESTAMP WHERE id = ?', [$first]);
        $second = $period($db, $id, $event, 10);
        expect($db->fetchAllAssociative(<<<'SQL'
            SELECT source, start_generation, end_generation FROM public.booking_registration_period
            WHERE registration_id = ? ORDER BY id
            SQL, [$id]))->toBe([
            ['source' => 'cms-content', 'start_generation' => 9, 'end_generation' => 10],
            ['source' => 'cms-content', 'start_generation' => 10, 'end_generation' => null],
        ]);
        expect($second)->toBeGreaterThan($first);
        expect(fn () => $db->transactional(static fn () => $db->delete('public.booking_registration', ['id' => $id])))
            ->toThrow(ForeignKeyConstraintViolationException::class);
    } finally {
        $db->rollBack();
    }
});

it('enforces exact key scope and refuses rollback while accepted history exists', function () use ($tables, $owner, $order, $receipt, $event): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
    $db->beginTransaction();

    try {
        $id = $owner($db);
        $orderId = $order($db, $event, $id);
        expect($receipt($db, $id, $orderId))->toBe(1);
        expect($receipt($db, $id, $orderId, 'intent.1'))->toBe(1);
        expect($receipt($db, $id, $orderId, 'Intent.1', 'booking.cancel'))->toBe(1);
        expect(fn () => $db->transactional(static fn () => $receipt($db, $id, $orderId)))
            ->toThrow(UniqueConstraintViolationException::class);
        expect(fn () => $db->transactional(static fn () => $receipt($db, $id, $orderId, "invalid\n")))
            ->toThrow(DriverException::class, 'violates check constraint');
        expect(fn () => $db->transactional(static fn () => $receipt($db, $event, $orderId)))
            ->toThrow(ForeignKeyConstraintViolationException::class);

        $migration = new Version20261124100000($db, new NullLogger());
        expect($migration->isTransactional())->toBeTrue();
        $migration->down(new Schema());
        expect(fn () => $db->transactional(static function (Connection $db) use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        }))->toThrow(DriverException::class, 'Booking history exists');
        expect($db->createSchemaManager()->tablesExist($tables))->toBeTrue();
        expect($db->fetchOne('SELECT id FROM public.booking_order WHERE id = ?', [$orderId]))->toBe($orderId);
        expect($db->fetchOne('SELECT count(*) FROM public.command_receipt WHERE actor_id = ?', [$id]))->toBe(3);
    } finally {
        $db->rollBack();
    }
});
