<?php

declare(strict_types=1);

use App\Module\Background\DTO\DeliveryClaim;
use App\Module\Background\DTO\DeliveryState;
use App\Module\Background\Repository\Delivery;
use Doctrine\DBAL\Connection;

it('commits a database effect and completion together and does not claim it again', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect(class_exists(Delivery::class))->toBeTrue();
    $delivery = new Delivery($db);
    $id = $db->fetchOne('SELECT gen_random_uuid()');
    $claim = $delivery->claim('jobs', $id, 'worker-a', 30);
    expect($claim)->toBeInstanceOf(DeliveryClaim::class);
    $effect = static function () use ($db, $id): void {
        $db->executeStatement("INSERT INTO public.sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES (?, '', 1, 1)", [$id]);
    };

    try {
        expect(fn () => $delivery->complete($claim, $effect))->toThrow(LogicException::class);
        expect(function () use ($db, $delivery, $claim, $effect): void {
            $db->transactional(static function () use ($delivery, $claim, $effect): void {
                $delivery->complete($claim, $effect);
                throw new RuntimeException('Roll back the outer transaction.');
            });
        })->toThrow(RuntimeException::class, 'Roll back the outer transaction.');
        expect($db->fetchOne('SELECT sess_id FROM public.sessions WHERE sess_id = ?', [$id]))->toBeFalse();
        expect($db->fetchOne('SELECT stage FROM public.background_delivery WHERE consumer = ? AND intent_id = ?', ['jobs', $id]))->toBe('processing');

        $db->transactional(static fn () => $delivery->complete($claim, $effect));
        expect($delivery->claim('jobs', $id, 'worker-b', 30))->toBe(DeliveryState::Completed);
        expect($db->fetchOne('SELECT sess_id FROM public.sessions WHERE sess_id = ?', [$id]))->toBe($id);
        expect($db->fetchOne('SELECT attempts FROM public.background_delivery WHERE consumer = ? AND intent_id = ?', ['jobs', $id]))->toBe(1);
    } finally {
        $db->executeStatement('DELETE FROM public.sessions WHERE sess_id = ?', [$id]);
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id = ?', [$id]);
    }
});

it('rejects an expired owner even when the lease is reclaimed with the same name', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $delivery = new Delivery($db);
    $id = $db->fetchOne('SELECT gen_random_uuid()');
    $claim = $delivery->claim('jobs', $id, 'worker', 30);
    expect($claim)->toBeInstanceOf(DeliveryClaim::class);

    try {
        expect($delivery->claim('jobs', $id, 'other-worker', 30))->toBe(DeliveryState::Processing);
        $db->executeStatement("UPDATE public.background_delivery SET lease_expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE intent_id = ?", [$id]);
        $recovered = $delivery->claim('jobs', $id, 'worker', 30);
        expect($recovered)->toBeInstanceOf(DeliveryClaim::class);
        expect($recovered->fencingToken)->toBe(2);
        expect($db->transactional(static fn () => $delivery->complete(
            $claim,
            static fn () => throw new RuntimeException('A stale effect must not run.'),
        )))->toBeFalse();
        $db->transactional(static fn () => $delivery->complete($recovered, static fn () => null));
        expect($delivery->claim('jobs', $id, 'other-worker', 30))->toBe(DeliveryState::Completed);
    } finally {
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id = ?', [$id]);
    }
});

it('does not start a seventh attempt after repeated abandoned leases', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $delivery = new Delivery($db);
    $id = $db->fetchOne('SELECT gen_random_uuid()');

    try {
        foreach (range(1, 6) as $attempt) {
            $claim = $delivery->claim('payment', $id, 'worker', 30);
            expect($claim)->toBeInstanceOf(DeliveryClaim::class);
            expect($claim->attempt)->toBe($attempt);
            $db->executeStatement("UPDATE public.background_delivery SET lease_expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE intent_id = ?", [$id]);
        }
        expect($delivery->claim('payment', $id, 'worker', 30))->toBe(DeliveryState::Failed);
        expect($db->fetchAssociative('SELECT attempts, error_code, next_attempt_at FROM public.background_delivery WHERE intent_id = ?', [$id]))
            ->toBe(['attempts' => 6, 'error_code' => 'lease_expired_outcome_unknown', 'next_attempt_at' => null]);
    } finally {
        $db->executeStatement('DELETE FROM public.background_delivery WHERE intent_id = ?', [$id]);
    }
});
