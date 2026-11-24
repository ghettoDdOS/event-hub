<?php

declare(strict_types=1);

use App\Module\Content\ContentSynchronizer;
use App\Module\Content\SnapshotConsumer;
use App\Module\Content\SnapshotSchema;
use App\Module\Content\SnapshotStore;
use App\Tests\Support\ContentSnapshotFixture as Fixture;
use Doctrine\DBAL\DriverManager;

require '/app/vendor/autoload.php';
require __DIR__.'/ContentSnapshotFixture.php';

$password = getenv('RELEASE_PASSWORD');
if (!\is_string($password) || 1 !== preg_match('/\A[a-f0-9]{64}\z/', $password)
    || "postgresql://release:$password@postgres:5432/release_probe?serverVersion=17&connect_timeout=3" !== getenv('DATABASE_URL')) {
    throw new RuntimeException('Dedicated release probe database required.');
}
$db = DriverManager::getConnection([
    'driver' => 'pdo_pgsql', 'host' => 'postgres', 'dbname' => 'release_probe', 'user' => 'release', 'password' => $password,
]);
$items = Fixture::items();
$items[2]['capacity'] = 800;
$items[2]['startsAt'] = gmdate('Y-m-d\TH:i:s\Z', time() + 172800);
$items[2]['registrationOpensAt'] = gmdate('Y-m-d\TH:i:s\Z', time() - 7200);
$snapshot = new SnapshotConsumer(Fixture::client(Fixture::snapshot($items)), new SnapshotSchema('https://cms.example.test'), 'release-probe-snapshot');
if ('applied' !== (new ContentSynchronizer($db, $snapshot, new SnapshotStore($db)))->once()) {
    throw new RuntimeException('Initial content snapshot was not applied.');
}
$db->executeStatement(<<<'SQL'
    WITH added AS (
        INSERT INTO identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        SELECT email, email, 'Release probe', ?, CASE WHEN i % 2 = 0 THEN 'ru' ELSE 'en' END, statement_timestamp()
        FROM generate_series(0, 999) i
        CROSS JOIN LATERAL (SELECT 'release-' || i::text || '@probe.example.test' AS email) generated
        RETURNING id
    )
    INSERT INTO identity_account_role (account_id, role) SELECT id, 'participant' FROM added
    SQL, [password_hash($password, PASSWORD_ARGON2ID)]);
echo "Seeded one published 800-seat event and 1000 verified test accounts.\n";
