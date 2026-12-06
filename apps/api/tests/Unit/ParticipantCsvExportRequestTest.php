<?php

declare(strict_types=1);

use App\Integration\Cms\CurrentOrganizerAssignments;
use App\Module\Background\Repository\Outbox;
use App\Module\Booking\Service\ParticipantCsvExportAccess;
use App\Module\Booking\Service\ParticipantCsvExportRequest;
use App\Module\Content\EventConditionsProvider;
use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\Service\AccountAccess;
use App\Module\Operations\OperationsAudit;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;

it('serializes participant export timestamps as UTC instants without filling absent readiness dates', function (
    string $status,
    string $createdAt,
    ?string $readyAt,
    ?string $expiresAt,
    string $expectedCreatedAt,
    ?string $expectedReadyAt,
    ?string $expectedExpiresAt,
): void {
    $actor = new AccountPrincipal('00000000-0000-4000-8000-000000000001', 1, 'CSV admin', true, ['admin'], false);
    $eventId = '00000000-0000-4000-8000-000000000002';
    $exportId = '00000000-0000-4000-8000-000000000003';
    $db = $this->createStub(Connection::class);
    $db->method('fetchAssociative')->willReturnOnConsecutiveCalls([
        'display_name' => 'CSV admin', 'verified' => true, 'employee' => false,
        'participant' => false, 'organizer' => false, 'admin' => true,
    ], [
        'id' => $exportId, 'event_id' => $eventId, 'status' => $status,
        'filter_status' => null, 'created_at' => $createdAt,
        'ready_at' => $readyAt, 'expires_at' => $expiresAt,
        'artifact_key' => null === $readyAt ? null : 'fixture.csv',
    ]);
    $db->method('fetchOne')->willReturnCallback(static function (string $sql, array $parameters) use ($exportId): false {
        expect($sql)->toContain('o.intent_key = ?')
            ->and($parameters)->toBe(['participant-csv-export:'.$exportId]);

        return false;
    });
    $access = new ParticipantCsvExportAccess($db, new AccountAccess($db, new NativePasswordHasher()),
        new CurrentOrganizerAssignments(new MockHttpClient(), 'https://cms.example.test', str_repeat('r', 32), null, null, new NullLogger()));
    $requests = new ParticipantCsvExportRequest($db, new EventConditionsProvider($db), $access,
        new Outbox($db), new OperationsAudit($db), new MockClock('2026-12-04T10:00:00Z'));

    $state = $requests->state($actor, $eventId, $exportId);

    expect([$state['createdAt'], $state['readyAt'], $state['expiresAt']])
        ->toBe([$expectedCreatedAt, $expectedReadyAt, $expectedExpiresAt])
        ->and($state['status'])->toBe($status)
        ->and($state['downloadAvailable'])->toBe('ready' === $status);
})->with([
    'ready PostgreSQL UTC offset' => ['ready', '2026-12-04 10:00:00+00:00', '2026-12-04 10:00:01+00:00', '2026-12-05 10:00:01+00:00',
        '2026-12-04T10:00:00Z', '2026-12-04T10:00:01Z', '2026-12-05T10:00:01Z'],
    'ready nonzero offsets' => ['ready', '2026-12-04 13:00:00+03:00', '2026-12-04 05:00:01-05:00', '2026-12-05 13:00:01+03:00',
        '2026-12-04T10:00:00Z', '2026-12-04T10:00:01Z', '2026-12-05T10:00:01Z'],
    'preparing nullable dates' => ['preparing', '2026-12-04 10:00:00+00:00', null, null,
        '2026-12-04T10:00:00Z', null, null],
    'failed nullable dates' => ['failed', '2026-12-04 10:00:00+00:00', null, null,
        '2026-12-04T10:00:00Z', null, null],
]);
