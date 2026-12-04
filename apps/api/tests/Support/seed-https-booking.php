<?php

declare(strict_types=1);

use App\Kernel;
use App\Module\Booking\DTO\CancellationRequest;
use App\Module\Booking\Service\CancelBooking;
use App\Module\Booking\Service\CreateBooking;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Module\Identity\Service\AccountAccess;
use App\Tests\Support\ContentSnapshotFixture;
use Doctrine\DBAL\Connection;

require dirname(__DIR__, 2).'/vendor/autoload.php';

try {
    $password = getenv('ACCEPTANCE_ACCOUNT_PASSWORD');
    if ('test' !== getenv('APP_ENV') || false === $password || \strlen($password) < 32) {
        throw new RuntimeException('An isolated HTTPS fixture runtime is required.');
    }
    $kernel = new Kernel('test', false);
    $kernel->boot();
    $db = $kernel->getContainer()->get('doctrine')->getConnection();
    $items = ContentSnapshotFixture::items();
    $items[2]['startsAt'] = gmdate('Y-m-d\TH:i:s\Z', time() + 86400);
    $items[2]['registrationOpensAt'] = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
    $restricted = '00000000-0000-4000-8000-000000000004';
    $items[] = array_replace($items[2], [
        'id' => $restricted,
        'title' => ['ru' => 'Закрытая программа HTTPS', 'en' => 'Restricted HTTPS programme'],
        'priceMinor' => 0,
    ]);
    $apply = static function (array $documents) use ($db): void {
        $consumer = new SnapshotConsumer(
            ContentSnapshotFixture::client(ContentSnapshotFixture::snapshot($documents)),
            new SnapshotSchema('https://cms.example.test'),
            'https-transport-fixture',
        );
        if ('applied' !== (new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once()) {
            throw new RuntimeException('Could not seed the accepted fixture snapshot.');
        }
    };
    $apply($items);
    $ownerId = $db->transactional(static function (Connection $db) use ($password): string {
        $ids = [];
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        foreach (['booking', 'attendee', 'cancelled'] as $role) {
            $email = "https-$role@example.test";
            $ids[$role] = (string) $db->fetchOne(<<<'SQL'
                INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
                VALUES (?, ?, 'HTTPS probe', ?, 'en', statement_timestamp())
                RETURNING id
                SQL, [$email, $email, $hash]);
            $db->executeStatement("INSERT INTO public.identity_account_role (account_id, role) VALUES (?, 'participant')", [$ids[$role]]);
        }

        return $ids['booking'];
    });
    $services = $kernel->getContainer()->get('test.service_container');
    $owner = $services->get(AccountAccess::class)->current($ownerId, 1)
        ?? throw new RuntimeException('Missing acceptance order owner.');
    $create = $services->get(CreateBooking::class);
    $place = static fn (string $role): array => $create->place($owner, [
        'eventId' => $restricted,
        'confirmedPriceMinor' => 0,
        'participants' => [['name' => 'HTTPS participant', 'email' => "https-$role@example.test"]],
    ], "https-catalog-$role");
    $place('attendee');
    $cancelled = $place('cancelled');
    $services->get(CancelBooking::class)->cancel(
        $owner,
        CancellationRequest::fromInput($cancelled['orderId'], ['scope' => 'whole']),
        'https-catalog-cancelled-order',
    );
    $items[3]['status'] = 'hidden';
    if ('booking' === getenv('ACCEPTANCE_BOOKING_JOURNEY')) {
        $items[] = array_replace($items[2], [
            'id' => '00000000-0000-4000-8000-000000000005',
            'title' => ['ru' => 'Бесплатная программа HTTPS', 'en' => 'Free HTTPS programme'],
            'priceMinor' => 0,
            'capacity' => 4,
        ]);
        $items[] = array_replace($items[2], [
            'id' => '00000000-0000-4000-8000-000000000006',
            'title' => ['ru' => 'Истёкшая бронь HTTPS', 'en' => 'Expired HTTPS hold'],
        ]);
        $items[] = array_replace($items[4], [
            'id' => '00000000-0000-4000-8000-000000000007',
            'capacity' => 2,
        ]);
        $apply($items);
        $expired = $create->place($owner, [
            'eventId' => $items[5]['id'],
            'confirmedPriceMinor' => 19900,
            'participants' => [['name' => 'Expired HTTPS participant', 'email' => 'https-expired@example.test']],
        ], 'https-booking-expiry');
        $db->executeStatement("UPDATE booking_order SET created_at = statement_timestamp() - INTERVAL '901 seconds',
            hold_expires_at = statement_timestamp() - INTERVAL '1 second' WHERE id = ?", [$expired['orderId']]);
        echo $expired['orderId'];
    } else {
        $apply($items);
    }
} catch (Throwable) {
    fwrite(STDERR, "HTTPS booking fixture setup failed.\n");
    exit(1);
}
