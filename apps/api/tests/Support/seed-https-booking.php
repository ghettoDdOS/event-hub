<?php

declare(strict_types=1);

use App\Kernel;
use App\Module\Content\ContentSynchronizer;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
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
    $consumer = new SnapshotConsumer(
        ContentSnapshotFixture::client(ContentSnapshotFixture::snapshot($items)),
        new SnapshotSchema('https://cms.example.test'),
        'https-transport-fixture',
    );
    if ('applied' !== (new ContentSynchronizer($db, $consumer, new SnapshotStore($db)))->once()) {
        throw new RuntimeException('Could not seed the accepted fixture snapshot.');
    }
    $db->transactional(static function (Connection $db) use ($password): void {
        $id = $db->fetchOne(<<<'SQL'
            INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
            VALUES ('https-booking@example.test', 'https-booking@example.test', 'HTTPS probe', ?, 'en', statement_timestamp())
            RETURNING id
            SQL, [password_hash($password, PASSWORD_ARGON2ID)]);
        $db->executeStatement("INSERT INTO public.identity_account_role (account_id, role) VALUES (?, 'participant')", [$id]);
    });
} catch (Throwable) {
    fwrite(STDERR, "HTTPS booking fixture setup failed.\n");
    exit(1);
}
