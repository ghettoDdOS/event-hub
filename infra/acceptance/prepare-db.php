<?php

declare(strict_types=1);

function acceptanceEvents(PDO $db, array $ids, bool $lock): array
{
    if ($lock) {
        // Booking creation and snapshot application lock these same document rows.
        $statement = $db->prepare('SELECT id FROM public.content_document WHERE id IN (?, ?) ORDER BY id FOR UPDATE');
        $statement->execute($ids);
        $statement->fetchAll();
    }

    $statement = $db->prepare(<<<'SQL'
        SELECT d.id, d.generation, d.document->>'status' AS status,
            (d.document->>'capacity')::int AS capacity,
            (d.document->>'priceMinor')::bigint AS "priceMinor",
            d.document->>'startsAt' AS "startsAt", d.document->>'registrationOpensAt' AS "opensAt",
            d.document->'title'->>'ru' AS "titleRu", d.document->'title'->>'en' AS "titleEn",
            (SELECT count(*) FROM public.booking_order WHERE event_id = d.id) AS orders,
            (SELECT count(*) FROM public.booking_registration WHERE event_id = d.id) AS registrations,
            (SELECT count(*) FROM public.booking_registration_period WHERE event_id = d.id) AS periods,
            COALESCE((SELECT used FROM public.booking_active_occupancy WHERE event_id = d.id), 0) AS occupied
        FROM public.content_document d
        WHERE d.kind = 'event' AND d.id IN (?, ?)
        ORDER BY d.id
        SQL);
    $statement->execute($ids);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

$input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$url = parse_url((string) getenv('DATABASE_URL'));
$address = $input['address'];
if ($input['origin'] !== getenv('WEB_ORIGIN')
    || !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
    || 'postgresql' !== ($url['scheme'] ?? null)
    || 'postgres' !== ($url['host'] ?? null)
    || $address !== gethostbyname('postgres')
    || 5432 !== ($url['port'] ?? 5432)
    || '/eventhub' !== ($url['path'] ?? null)
    || 'eventhub' !== ($url['user'] ?? null)
    || !isset($url['pass'])) {
    exit(2);
}

$db = new PDO("pgsql:host=$address;port=5432;dbname=eventhub;connect_timeout=3", 'eventhub', rawurldecode($url['pass']));
if ($address !== $db->query('SELECT host(inet_server_addr())')->fetchColumn()) {
    exit(2);
}

$db->beginTransaction();
$seed = isset($input['expected']);
if (!$seed) {
    $db->exec('SET TRANSACTION READ ONLY');
}
$db->exec("SET LOCAL lock_timeout = '2s'");
$db->exec("SET LOCAL statement_timeout = '10s'");
$events = acceptanceEvents($db, $input['ids'], $seed);
$now = $db->query('SELECT statement_timestamp()')->fetchColumn();

if (!$seed) {
    $db->commit();
    echo json_encode(['now' => $now, 'events' => $events], JSON_THROW_ON_ERROR);

    return;
}

if (2 !== count($events) || $events !== $input['expected'] || 5000 !== $input['users']
    || 1 !== preg_match('/\A[a-z0-9][a-z0-9-]{0,39}\z/', $input['window'])
    || 1 !== preg_match('/\A[a-f0-9]{64}\z/', $input['password'])) {
    $db->rollBack();
    exit(3);
}
foreach ($events as $event) {
    if (0 !== $event['orders'] || 0 !== $event['registrations'] || 0 !== $event['periods'] || 0 !== $event['occupied']) {
        $db->rollBack();
        exit(3);
    }
}

$statement = $db->prepare(<<<'SQL'
    WITH emails AS (
        SELECT 'participant-' || i || '@' || ? || '.load.acceptance.test' AS email, i
        FROM generate_series(1, 5000) AS i
    ), added AS (
        INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        SELECT email, email, 'Acceptance participant', ?, CASE WHEN i % 2 = 0 THEN 'en' ELSE 'ru' END, statement_timestamp()
        FROM emails
        RETURNING id
    )
    INSERT INTO public.identity_account_role (account_id, role) SELECT id, 'participant' FROM added
    SQL);
$statement->execute([$input['window'], password_hash($input['password'], PASSWORD_ARGON2ID)]);
if (5000 !== $statement->rowCount()) {
    $db->rollBack();
    exit(4);
}
$db->commit();
echo json_encode(['created' => $statement->rowCount()], JSON_THROW_ON_ERROR);
