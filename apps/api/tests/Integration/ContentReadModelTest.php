<?php

declare(strict_types=1);

use App\Module\Content\EventConditionsProvider;
use App\Module\Content\UnknownEvent;
use Doctrine\DBAL\Connection;

it('has durable content storage without an editable catalog', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->fetchOne("SELECT to_regclass('public.content_document')"))->toBe('content_document')
        ->and($db->fetchOne('SELECT generation FROM content_sync_state WHERE id = 1'))->toBe(0);
});

it('rejects unknown events rather than inventing conditions', function (): void {
    self::bootKernel();
    $provider = self::getContainer()->get(EventConditionsProvider::class);
    expect(fn () => $provider->known('00000000-0000-4000-8000-000000000001'))->toThrow(UnknownEvent::class);
});

it('keeps accepted conditions across an independent kernel and connection', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $id = '00000000-0000-4000-8000-000000000001';
    $db->executeStatement("INSERT INTO content_document (id,kind,generation,document) VALUES (?, 'event', 7, ?)", [$id, json_encode([
        'status' => 'published', 'startsAt' => '2030-01-01T12:00:00Z',
        'registrationOpensAt' => '2020-01-01T12:00:00Z', 'capacity' => 25, 'priceMinor' => 19900,
    ], JSON_THROW_ON_ERROR)]);
    try {
        $db->close();
        self::ensureKernelShutdown();
        self::bootKernel();
        $known = self::getContainer()->get(EventConditionsProvider::class)->known($id);
        expect($known->generation)->toBe(7)->and($known->capacity)->toBe(25)
            ->and($known->priceMinor)->toBe(19900)->and($known->status)->toBe('published');
    } finally {
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM content_document WHERE id = ?', [$id]);
    }
});
