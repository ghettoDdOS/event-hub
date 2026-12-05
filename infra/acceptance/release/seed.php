<?php

declare(strict_types=1);

use App\Module\Content\ContentSynchronizer;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\DriverManager;

require '/app/vendor/autoload.php';
require '/support/ContentSnapshotFixture.php';

$secret = getenv('RELEASE_SECRET');
if (!\is_string($secret) || 1 !== preg_match('/\A[a-f0-9]{64}\z/', $secret)
    || "postgresql://rehearsal:$secret@postgres:5432/rehearsal?serverVersion=17&connect_timeout=3" !== getenv('DATABASE_URL')) {
    throw new RuntimeException('Dedicated release rehearsal database required.');
}

$db = DriverManager::getConnection([
    'driver' => 'pdo_pgsql', 'host' => 'postgres', 'dbname' => 'rehearsal', 'user' => 'rehearsal', 'password' => $secret,
]);

$items = Fixture::items();
$items[2]['startsAt'] = gmdate('Y-m-d\TH:i:s\Z', time() + 172800);
$items[2]['registrationOpensAt'] = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
$items[2]['capacity'] = 4;
$snapshot = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'pair-release-snapshot');
if ('applied' !== (new ContentSynchronizer($db, $snapshot, new SnapshotStore($db)))->once()) {
    throw new RuntimeException('Synthetic snapshot was not applied.');
}

$db->executeStatement(<<<'SQL'
    WITH added AS (
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        SELECT email, email, 'Pair release', ?, 'en', statement_timestamp()
        FROM generate_series(0, 2) i
        CROSS JOIN LATERAL (SELECT 'pair-release-' || i::text || '@probe.example.test' AS email) generated
        RETURNING id
    )
    INSERT INTO identity_account_role (account_id, role) SELECT id, 'participant' FROM added
    SQL, [password_hash($secret, PASSWORD_ARGON2ID)]);
echo "Seeded a synthetic four-place event and three verified participants.\n";
