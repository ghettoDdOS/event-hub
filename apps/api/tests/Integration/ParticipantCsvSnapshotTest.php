<?php

declare(strict_types=1);

use App\Module\Booking\DTO\BookingRejected;
use App\Module\Booking\Service\ParticipantCsvSnapshot;
use App\Tests\Support\ParticipantCsvFixture as Fixture;
use Doctrine\DBAL\Connection;

beforeEach(function (): void {
    self::bootKernel();
    self::getContainer()->get(Connection::class)->beginTransaction();
});

afterEach(function (): void {
    self::getContainer()->get(Connection::class)->rollBack();
});

it('writes all four registration statuses with Moscow confirmation dates and a fixed CSV header', function (): void {
    $db = self::getContainer()->get(Connection::class);
    Fixture::seed($db, 4);
    $db->executeStatement(<<<'SQL'
        UPDATE booking_registration SET status = 'cancelled', cancelled_at = '2026-12-01T12:00:00Z'
        WHERE delivery_email = 'person-2@example.test'
        SQL);
    $db->executeStatement(<<<'SQL'
        UPDATE booking_registration SET status = 'held', confirmed_at = NULL
        WHERE delivery_email = 'person-3@example.test'
        SQL);
    $db->executeStatement(<<<'SQL'
        UPDATE booking_registration SET status = 'expired', confirmed_at = NULL, expired_at = '2026-11-30T12:15:00Z'
        WHERE delivery_email = 'person-4@example.test'
        SQL);
    $csv = (new ParticipantCsvSnapshot($db))->generate(Fixture::EVENT, null);
    expect($csv)->toBe("\xEF\xBB\xBFe-mail,имя,\"дата записи\",\"статус записи\"\r\n"
        ."person-1@example.test,\"Person 1\",2026-11-30T15:05:00+03:00,Подтверждена\r\n"
        ."person-2@example.test,\"Person 2\",2026-11-30T15:05:00+03:00,Отменена\r\n"
        ."person-3@example.test,\"Person 3\",,Бронь\r\n"
        ."person-4@example.test,\"Person 4\",,Истекла\r\n");
});

it('neutralizes formula cells without damaging CSV quotes, newlines or backslashes', function (string $value, string $expected): void {
    $db = self::getContainer()->get(Connection::class);
    Fixture::seed($db, 1);
    $db->executeStatement('UPDATE booking_registration SET delivery_email = ?, display_name = ? WHERE event_id = ?', [$value, $value, Fixture::EVENT]);
    $csv = (new ParticipantCsvSnapshot($db))->generate(Fixture::EVENT, null);
    $stream = fopen('php://temp', 'w+b');
    try {
        fwrite($stream, $csv);
        rewind($stream);
        expect(fread($stream, 3))->toBe("\xEF\xBB\xBF");
        fgetcsv($stream, escape: '');
        expect(fgetcsv($stream, escape: ''))->toBe([$expected, $expected, '2026-11-30T15:05:00+03:00', 'Подтверждена'])
            ->and(fgetcsv($stream, escape: ''))->toBeFalse();
    } finally {
        fclose($stream);
    }
})->with([
    'equals' => ['=1+1', "'=1+1"],
    'plus' => ['+1+1', "'+1+1"],
    'minus' => ['-1+1', "'-1+1"],
    'at' => ['@SUM(1)', "'@SUM(1)"],
    'tab' => ["\t1+1", "'\t1+1"],
    'carriage return' => ["\r1+1", "'\r1+1"],
    'newline' => ["\n1+1", "'\n1+1"],
    'space before formula' => ['  =1+1', "'  =1+1"],
    'punctuation and newline' => ["A, \"B\"\nC\\D", "A, \"B\"\nC\\D"],
]);

it('includes exactly 15000 rows in stable order without a page cursor', function (): void {
    $db = self::getContainer()->get(Connection::class);
    Fixture::seed($db, 15000);
    $csv = (new ParticipantCsvSnapshot($db))->generate(Fixture::EVENT, null);
    expect(substr_count($csv, "\r\n"))->toBe(15001)
        ->and($csv)->toContain("person-1@example.test,\"Person 1\",2026-11-30T15:05:00+03:00,Подтверждена\r\n")
        ->and($csv)->toEndWith("person-15000@example.test,\"Person 15000\",2026-11-30T15:05:00+03:00,Подтверждена\r\n");
});

it('rejects the 15001st matching row instead of returning a truncated CSV', function (): void {
    $db = self::getContainer()->get(Connection::class);
    Fixture::seed($db, 15001);
    expect(fn () => (new ParticipantCsvSnapshot($db))->generate(Fixture::EVENT, null))
        ->toThrow(BookingRejected::class, 'EXPORT_TOO_LARGE');
});

it('applies the captured event and status filter before the row limit', function (): void {
    $db = self::getContainer()->get(Connection::class);
    Fixture::seed($db, 15001);
    $db->executeStatement(<<<'SQL'
        UPDATE booking_registration SET status = 'cancelled', cancelled_at = '2026-12-01T12:00:00Z'
        WHERE delivery_email <> 'person-1@example.test' AND event_id = ?
        SQL, [Fixture::EVENT]);
    $snapshot = new ParticipantCsvSnapshot($db);
    expect($snapshot->generate(Fixture::EVENT, 'confirmed'))->toBe(
        "\xEF\xBB\xBFe-mail,имя,\"дата записи\",\"статус записи\"\r\n"
        ."person-1@example.test,\"Person 1\",2026-11-30T15:05:00+03:00,Подтверждена\r\n",
    )->and($snapshot->generate('cccccccc-cccc-4ccc-8ccc-cccccccccccc', null))
        ->toBe("\xEF\xBB\xBFe-mail,имя,\"дата записи\",\"статус записи\"\r\n");
});

it('keeps the generated snapshot unchanged when a registration changes after generation', function (): void {
    $db = self::getContainer()->get(Connection::class);
    Fixture::seed($db, 2);
    $db->executeStatement(<<<'SQL'
        UPDATE booking_registration SET status = 'cancelled', cancelled_at = '2026-12-01T12:00:00Z'
        WHERE delivery_email = 'person-1@example.test'
        SQL);
    $snapshot = new ParticipantCsvSnapshot($db);
    $csv = $snapshot->generate(Fixture::EVENT, null);
    $db->executeStatement(<<<'SQL'
        UPDATE booking_registration SET status = 'cancelled', cancelled_at = '2026-12-01T12:00:00Z'
        WHERE delivery_email = 'person-2@example.test'
        SQL);
    expect($csv)->toContain("person-1@example.test,\"Person 1\",2026-11-30T15:05:00+03:00,Отменена\r\n")
        ->toContain("person-2@example.test,\"Person 2\",2026-11-30T15:05:00+03:00,Подтверждена\r\n")
        ->and($snapshot->generate(Fixture::EVENT, null))
        ->toContain("person-2@example.test,\"Person 2\",2026-11-30T15:05:00+03:00,Отменена\r\n");
});
