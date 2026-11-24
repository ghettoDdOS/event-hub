<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261123120000;
use DoctrineMigrations\Version20261123123000;
use Psr\Log\NullLogger;

it('creates dedicated background tables without a plaintext proof payload', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);

    expect($db->createSchemaManager()->tablesExist(['background_outbox', 'background_delivery', 'notification_delivery']))->toBeTrue();
    expect($db->fetchOne("SELECT data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'background_outbox' AND column_name = 'reference_id'"))->toBe('uuid');
    expect($db->fetchOne("SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'background_outbox' AND data_type IN ('json', 'jsonb', 'bytea', 'text')"))->toBe(0);
    expect($db->fetchAllKeyValue("SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'notification_delivery' AND column_name LIKE 'proof_%' ORDER BY column_name"))
        ->toBe(['proof_ciphertext' => 'bytea', 'proof_expires_at' => 'timestamp with time zone', 'proof_key_id' => 'character varying']);
});

it('keeps exactly one persisted intent for the same durable key', function (string $insert): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->createSchemaManager()->tablesExist(['background_outbox', 'background_delivery', 'notification_delivery']))->toBeTrue();
    $db->beginTransaction();

    try {
        expect($db->executeStatement($insert))->toBe(1);
        expect($db->executeStatement($insert))->toBe(0);
    } finally {
        $db->rollBack();
    }
})->with([
    'outbox intent key' => "INSERT INTO public.background_outbox (intent_key, message_type, schema_version, reference_id) VALUES ('test:durable:1', 'test.event', 1, '81a1e4a4-8cc4-4264-9a36-f02f31537acd') ON CONFLICT DO NOTHING",
    'consumer and intent' => "INSERT INTO public.background_delivery (consumer, intent_id) VALUES ('test.consumer', '81a1e4a4-8cc4-4264-9a36-f02f31537acd') ON CONFLICT DO NOTHING",
    'notification cause, recipient and kind' => "INSERT INTO public.notification_delivery (cause, recipient, kind, locale, template_version) VALUES ('test:notification:1', 'example@example.test', 'test.notification', 'en', 1) ON CONFLICT DO NOTHING",
]);

it('requires a positive fencing token for every active lease', function (string $table, string $insert): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $db->beginTransaction();

    try {
        $db->executeStatement($insert);

        expect($db->executeStatement("UPDATE public.$table SET lease_owner = 'worker-1', lease_expires_at = CURRENT_TIMESTAMP, fencing_token = 1"))->toBe(1);
        expect(fn () => $db->executeStatement("UPDATE public.$table SET fencing_token = 0"))
            ->toThrow(DriverException::class, 'violates check constraint');
    } finally {
        $db->rollBack();
    }
})->with('durable background history');

it('refuses to remove a background schema that has history', function (string $table, string $insert): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->createSchemaManager()->tablesExist([$table]))->toBeTrue();
    $migration = new Version20261123120000($db, new NullLogger());
    $migration->down(new Schema());
    expect($migration->isTransactional())->toBeTrue();
    $db->beginTransaction();

    try {
        $db->executeStatement($insert);
        expect(fn () => $db->transactional(function (Connection $db) use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        }))->toThrow(DriverException::class, 'Durable background history exists');
        expect($db->createSchemaManager()->tablesExist(['background_outbox', 'background_delivery', 'notification_delivery']))->toBeTrue();
        expect($db->fetchOne("SELECT count(*) FROM public.$table"))->toBe(1);
    } finally {
        $db->rollBack();
    }
})->with('durable background history');

it('preserves the original outbox row across the retry expansion and refuses rollback once retries exist', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $apply = static function (Connection $db, bool $up): void {
        $migration = new Version20261123123000($db, new NullLogger());
        $up ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    };
    $db->beginTransaction();

    try {
        $id = $db->fetchOne("INSERT INTO public.background_outbox (intent_key, message_type, schema_version, reference_id)
            VALUES ('test:durable:expand', 'jobs.fixture', 1, gen_random_uuid()) RETURNING id");
        $apply($db, false);
        expect($db->fetchOne('SELECT id FROM public.background_outbox WHERE id = ?', [$id]))->toBe($id);
        $apply($db, true);
        expect($db->fetchOne('SELECT delivery_intent_id FROM public.background_outbox WHERE id = ?', [$id]))->toBeNull();
        $db->executeStatement("INSERT INTO public.background_outbox (intent_key, message_type, schema_version, reference_id, delivery_intent_id)
            VALUES ('test:durable:retry', 'jobs.fixture', 1, gen_random_uuid(), ?)", [$id]);
        expect(fn () => $db->transactional(static fn () => $apply($db, false)))
            ->toThrow(DriverException::class, 'Background retry history exists');
        expect($db->fetchOne("SELECT delivery_intent_id FROM public.background_outbox WHERE intent_key = 'test:durable:retry'"))->toBe($id);
    } finally {
        $db->rollBack();
    }
});

dataset('durable background history', [
    'published outbox' => ['background_outbox', "INSERT INTO public.background_outbox (intent_key, message_type, schema_version, reference_id, published_at) VALUES ('test:durable:2', 'test.event', 1, '81a1e4a4-8cc4-4264-9a36-f02f31537acd', CURRENT_TIMESTAMP)"],
    'completed consumer' => ['background_delivery', "INSERT INTO public.background_delivery (consumer, intent_id, stage) VALUES ('test.consumer', '81a1e4a4-8cc4-4264-9a36-f02f31537acd', 'completed')"],
    'completed notification' => ['notification_delivery', "INSERT INTO public.notification_delivery (cause, recipient, kind, locale, template_version, stage) VALUES ('test:notification:2', 'example@example.test', 'test.notification', 'ru', 1, 'completed')"],
]);
