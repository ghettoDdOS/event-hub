<?php

declare(strict_types=1);

use App\Kernel;
use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\Service\CreateBooking;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\EventConditionsProvider;
use App\Module\Content\KnownConditions;
use App\Module\Content\SnapshotStore;
use App\Module\Content\SyncFailure;
use App\Module\Identity\Service\AccountAccess;
use App\Tests\Support\BookingSnapshotRace;
use App\Tests\Support\LiveSnapshotProbe as Probe;
use Doctrine\DBAL\Connection;

require dirname(__DIR__).'/bootstrap.php';

function checkLiveGate(bool $condition, string $label): void
{
    if (!$condition) {
        throw new LogicException($label);
    }
}

/** @return array{status: string, price: int, capacity: int, starts: string, opens: string} */
function liveTerms(KnownConditions $event): array
{
    return ['status' => $event->status, 'price' => $event->priceMinor, 'capacity' => $event->capacity,
        'starts' => $event->startsAt->format(DATE_ATOM), 'opens' => $event->registrationOpensAt->format(DATE_ATOM)];
}

/** @return array<string, mixed> */
function liveLedger(Connection $db, string $key): array
{
    return $db->fetchAssociative(<<<'SQL'
        SELECT o.id, o.unit_price_minor AS price, o.total_minor AS total, o.content_generation AS generation,
            o.status, o.created_at, o.hold_expires_at, o.participant_count AS places, r.result_status,
            (SELECT count(*) FROM booking_registration b JOIN booking_registration_period p ON p.registration_id=b.id
             WHERE b.order_id=o.id AND b.status='held' AND p.start_generation=o.content_generation AND p.end_generation IS NULL)
             AS active_periods
        FROM command_receipt r JOIN booking_order o ON o.id=r.result_id AND o.owner_id=r.actor_id
        WHERE r.operation='booking.create' AND r.idempotency_key=?
        SQL, [$key]) ?: [];
}

function liveUsed(Connection $db): int
{
    return (int) $db->fetchOne('SELECT used FROM booking_active_occupancy WHERE event_id=?', [Probe::EVENT]);
}

$stage = 'boot';
try {
    $kernel = new Kernel('test', true);
    $kernel->boot();
    $container = $kernel->getContainer()->get('test.service_container');
    $db = $container->get(Connection::class);
    $consumer = Probe::consumer($db, $container);
    $conditions = $container->get(EventConditionsProvider::class);
    $mode = $argv[1] ?? '';
    $stage = 'baseline';
    if ('baseline' === $mode) {
        $sync = (new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once();
        checkLiveGate(in_array($sync, ['applied', 'unchanged'], true), $sync);
    } else {
        checkLiveGate('race' === $mode, 'invalid_probe_mode');
    }
    $before = $conditions->known(Probe::EVENT);
    $barrier = $conditions->known(Probe::BARRIER);
    $terms = liveTerms($before);
    checkLiveGate('published' === $terms['status'] && 150000 === $terms['price'] && 50 === $terms['capacity']
        && 'published' === $barrier->status && 0 === $barrier->priceMinor && 50 === $barrier->capacity
        && $barrier->generation === $before->generation
        && $before->registrationIsOpen(new DateTimeImmutable()), 'unexpected_baseline');
    if ('baseline' === $mode) {
        fwrite(STDOUT, json_encode(['sync' => $sync, 'generation' => $before->generation, 'terms' => $terms,
            'barrier' => liveTerms($barrier), 'used' => liveUsed($db)], JSON_THROW_ON_ERROR)."\n");
        exit(0);
    }
    $stage = 'scenario';
    $case = $argv[2] ?? '';
    $order = $argv[3] ?? '';
    checkLiveGate(in_array($order, ['apply-first', 'booking-first'], true), 'invalid_lock_order');
    [$expected, $rejection] = match ($case) {
        'price' => [array_replace($terms, ['price' => 175000]), 'PRICE_CHANGED'],
        'publication' => [array_replace($terms, ['status' => 'hidden']), 'BOOKING_CLOSED'],
        'capacity' => [array_replace($terms, ['capacity' => 1]), 'INSUFFICIENT_CAPACITY'],
        default => throw new LogicException('invalid_gate_case'),
    };
    $applyFirst = 'apply-first' === $order;
    $prefix = 'gate111-'.$case.'-'.$order;
    $address = static fn (string $suffix): string => $prefix.'-'.$suffix.'@booking-gate.example.test';
    $owner = $db->transactional(static function (Connection $db) use ($address): string {
        $id = $db->fetchOne(<<<'SQL'
            INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
            VALUES (?, ?, 'Isolated gate account', '!no-login', 'en', statement_timestamp()) RETURNING id
            SQL, [$address('owner'), $address('owner')]);
        $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'participant')", [$id]);

        return $id;
    });
    $principal = $container->get(AccountAccess::class)->current($owner, 1) ?? throw new LogicException('owner_missing');
    $booking = $container->get(CreateBooking::class);
    $input = static fn (string ...$names): array => ['eventId' => Probe::EVENT, 'confirmedPriceMinor' => 150000,
        'participants' => array_map(static fn (string $name): array => ['name' => $name, 'email' => $address($name)], $names)];
    $stage = 'original_booking';
    $originalInput = $input('original-a', 'original-b');
    $original = $booking->place($principal, $originalInput, $prefix.'-original');
    $oldLedger = liveLedger($db, $prefix.'-original');
    $used = liveUsed($db);
    checkLiveGate(2 === ($oldLedger['active_periods'] ?? null) && $before->generation === $oldLedger['generation'], 'original_ledger');

    $stage = 'lock_chain';
    $trialInput = $input('contender');
    $trialKey = $prefix.'-race';
    $report = BookingSnapshotRace::run($db, $owner, Probe::EVENT, Probe::BARRIER, $applyFirst, $trialInput, $trialKey, 'live');
    $stage = 'postconditions';
    $after = $conditions->known(Probe::EVENT);
    $newBarrier = $conditions->known(Probe::BARRIER);
    checkLiveGate('applied' === $report['sync'] && $before->generation + 1 === $after->generation
        && $after->generation === $newBarrier->generation && $expected === liveTerms($after)
        && liveTerms($barrier) === liveTerms($newBarrier), 'new_terms_or_generation');
    checkLiveGate($booking->place($principal, $originalInput, $prefix.'-original') === $original
        && liveLedger($db, $prefix.'-original') === $oldLedger, 'original_changed');
    $trialLedger = liveLedger($db, $trialKey);
    if ($applyFirst) {
        checkLiveGate(['code' => $rejection] === $report['booking'] && [] === $trialLedger, 'unexpected_apply_first_result');
    } else {
        checkLiveGate(($report['booking']['orderId'] ?? null) === ($trialLedger['id'] ?? false)
            && 150000 === $trialLedger['price'] && 150000 === $trialLedger['total'] && 1 === $trialLedger['places']
            && 'held' === $trialLedger['status'] && 201 === $trialLedger['result_status']
            && $before->generation === $trialLedger['generation'] && 1 === $trialLedger['active_periods']
            && $booking->place($principal, $trialInput, $trialKey) === $report['booking'], 'unexpected_booking_first_result');
    }
    try {
        $booking->place($principal, $input('fresh'), $prefix.'-fresh');
        throw new LogicException('fresh_order_unexpectedly_accepted');
    } catch (BookingRejected $error) {
        checkLiveGate($rejection === $error->getMessage(), 'fresh_order_wrong_rejection');
    }
    $active = liveUsed($db);
    checkLiveGate($used + ($applyFirst ? 0 : 1) === $active && [] === liveLedger($db, $prefix.'-fresh'), 'unexpected_occupancy_or_receipt');
    fwrite(STDOUT, json_encode(['case' => $case, 'lockOrder' => $order, 'generationBefore' => $before->generation,
        'generationAfter' => $after->generation, 'terms' => $expected, 'priorPlaces' => $used, 'activePlaces' => $active,
        'remainingPlaces' => max(0, $after->capacity - $active), 'freshRejection' => $rejection,
        'acceptedRaceGeneration' => $trialLedger['generation'] ?? null], JSON_THROW_ON_ERROR)."\n");
} catch (Throwable $error) {
    $reason = match (true) {
        $error instanceof SyncFailure => $error->reason,
        $error instanceof BookingRejected => $error->getMessage(),
        $error instanceof LogicException => $error->getMessage(),
        default => 'probe_failed',
    };
    fwrite(STDERR, 'Gate 11.1 failed at '.$stage.': '.$reason."\n");
    exit(1);
}
