<?php

declare(strict_types=1);

use EventHub\Content\EventTime;

beforeEach(function (): void {
    $file = dirname(__DIR__, 2) . '/local/modules/eventhub.content/lib/EventTime.php';
    if (is_file($file)) {
        require_once $file;
    }
});

it('resolves local dates independently of the editor and server timezone', function (): void {
    $previous = date_default_timezone_get();
    try {
        foreach (['Europe/Moscow', 'Pacific/Honolulu', 'UTC'] as $serverZone) {
            date_default_timezone_set($serverZone);
            expect(EventTime::fromLocal('2026-11-20T19:00', 'Asia/Novosibirsk'))->toBe('2026-11-20T12:00:00Z')
                ->and(EventTime::fromLocal('2026-11-20T19:00:31', 'Asia/Kathmandu'))->toBe('2026-11-20T13:15:31Z');
        }
    } finally {
        date_default_timezone_set($previous);
    }
});

it('requires a matching explicit offset for a repeated local time', function (): void {
    expect(fn() => EventTime::fromLocal('2026-10-25T02:30', 'Europe/Berlin'))->toThrow(DomainException::class)
        ->and(EventTime::fromLocal('2026-10-25T02:30', 'Europe/Berlin', '+02:00'))->toBe('2026-10-25T00:30:00Z')
        ->and(EventTime::fromLocal('2026-10-25T02:30', 'Europe/Berlin', '+01:00'))->toBe('2026-10-25T01:30:00Z')
        ->and(fn() => EventTime::fromLocal('2026-10-25T02:30', 'Europe/Berlin', '+03:00'))->toThrow(DomainException::class)
        ->and(EventTime::fromLocal('2026-04-05T01:45', 'Australia/Lord_Howe', '+11:00'))->toBe('2026-04-04T14:45:00Z')
        ->and(EventTime::fromLocal('2026-04-05T01:45', 'Australia/Lord_Howe', '+10:30'))->toBe('2026-04-04T15:15:00Z');
});

it('rejects gaps, rolled dates, non-IANA zones and inconsistent offsets', function (): void {
    foreach ([
        ['2026-03-29T02:30', 'Europe/Berlin', null],
        ['2026-03-29T02:30', 'Europe/Berlin', '+01:00'],
        ['2011-12-30T12:00', 'Pacific/Apia', null],
        ['2026-02-30T12:00', 'Europe/Moscow', null],
        ['2026-11-20T24:00', 'Europe/Moscow', null],
        ['2026-11-20T12:60', 'Europe/Moscow', null],
        ['2026-11-20 12:00', 'Europe/Moscow', null],
        ['2026-11-20T12:00Z', 'Europe/Moscow', null],
        ['2026-11-20T12:00', '+03:00', null],
        ['2026-11-20T12:00', 'MSK', null],
        ['2026-11-20T12:00', 'Europe/Unknown', null],
        ['2026-11-20T12:00', 'Asia/Novosibirsk', '+03:00'],
        ['2026-11-20T12:00', 'Europe/Berlin', '+1:00'],
    ] as [$local, $zone, $offset]) {
        expect(fn() => EventTime::fromLocal($local, $zone, $offset))->toThrow(DomainException::class);
    }
});

it('displays the same saved UTC instant in the current venue zone without moving it', function (): void {
    expect(EventTime::display('2026-10-25T01:30:00Z', 'Europe/Berlin'))->toBe(['local' => '2026-10-25T02:30:00', 'offset' => '+01:00'])
        ->and(EventTime::display('2026-10-25T01:30:00Z', 'Asia/Novosibirsk'))->toBe(['local' => '2026-10-25T08:30:00', 'offset' => '+07:00'])
        ->and(EventTime::display('2026-11-20T12:00:00Z', 'UTC'))->toBe(['local' => '2026-11-20T12:00:00', 'offset' => '+00:00']);
    foreach (['2026-02-30T12:00:00Z', '2026-11-20T12:00:00+00:00', '2026-11-20T12:00Z', ''] as $invalid) {
        expect(fn() => EventTime::display($invalid, 'UTC'))->toThrow(DomainException::class);
    }
});

it('does not round historical timezone offsets to whole minutes', function (): void {
    expect(EventTime::display('1890-01-01T12:00:00Z', 'Europe/Paris'))->toBe(['local' => '1890-01-01T12:09:21', 'offset' => '+00:09:21'])
        ->and(EventTime::fromLocal('1890-01-01T12:09:21', 'Europe/Paris', '+00:09:21'))->toBe('1890-01-01T12:00:00Z')
        ->and(fn() => EventTime::fromLocal('1890-01-01T12:09:21', 'Europe/Paris', '+00:09'))->toThrow(DomainException::class);
});
