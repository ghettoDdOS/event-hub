<?php

declare(strict_types=1);

use App\Module\Identity\CanonicalEmail;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261123140000;
use Psr\Log\NullLogger;

it('enforces unique comparison keys and keeps new accounts unconfirmed and without employee status', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->createSchemaManager()->tablesExist(['identity_account', 'identity_account_role', 'identity_proof']))->toBeTrue();
    $db->beginTransaction();

    try {
        $insert = static function (string $mail) use ($db): array|false {
            $email = CanonicalEmail::fromInput($mail);

            return $db->fetchAssociative(<<<'SQL'
                INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale)
                VALUES (?, ?, 'Example', 'fixture-hash', 'en')
                RETURNING id, delivery_email, email_verified_at, employee, active, credential_version
                SQL, [$email->comparisonKey, $email->deliveryAddress]);
        };
        expect($insert('Имя+Tag@домен.рф'))->toMatchArray([
            'delivery_email' => 'Имя+Tag@xn--d1acufc.xn--p1ai',
            'email_verified_at' => null,
            'employee' => false,
            'active' => true,
            'credential_version' => 1,
        ]);
        expect($insert('имя@домен.рф'))->toBeArray();
        expect(fn () => $db->transactional(static fn () => $insert('имя+tag@XN--D1ACUFC.XN--P1AI')))
            ->toThrow(UniqueConstraintViolationException::class);
    } finally {
        $db->rollBack();
    }
});

it('restricts roles and proof digests and protects existing accounts during rollback', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect(class_exists(Version20261123140000::class))->toBeTrue();
    $db->beginTransaction();

    try {
        $account = $db->fetchOne(<<<'SQL'
            INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale)
            VALUES ('fixture@example.test', 'Fixture@example.test', 'Example', 'fixture-hash', 'ru')
            RETURNING id
            SQL);
        $role = static fn (string $name): int|string => $db->executeStatement(
            'INSERT INTO public.identity_account_role (account_id, role) VALUES (?, ?)', [$account, $name],
        );
        $proof = static fn (string $purpose, string $hex): int|string => $db->executeStatement(<<<'SQL'
            INSERT INTO public.identity_proof (account_id, purpose, digest, expires_at)
            VALUES (?, ?, decode(?, 'hex'), CURRENT_TIMESTAMP + INTERVAL '1 hour')
            SQL, [$account, $purpose, $hex]);
        expect($role('participant'))->toBe(1);
        expect(fn () => $db->transactional(static fn () => $role('participant')))->toThrow(UniqueConstraintViolationException::class);
        expect(fn () => $db->transactional(static fn () => $role('employee')))->toThrow(DriverException::class, 'violates check constraint');
        expect($proof('verify_email', str_repeat('a', 64)))->toBe(1);
        expect(fn () => $db->transactional(static fn () => $proof('reset_password', str_repeat('a', 64))))
            ->toThrow(UniqueConstraintViolationException::class);
        expect(fn () => $db->transactional(static fn () => $proof('reset_password', '00')))
            ->toThrow(DriverException::class, 'violates check constraint');
        expect(fn () => $db->transactional(static fn () => $proof('unknown', str_repeat('b', 64))))
            ->toThrow(DriverException::class, 'violates check constraint');
        expect(fn () => $db->transactional(static fn (Connection $db) => $db->executeStatement(
            'DELETE FROM public.identity_account WHERE id = ?', [$account],
        )))->toThrow(ForeignKeyConstraintViolationException::class);

        $migration = new Version20261123140000($db, new NullLogger());
        expect($migration->isTransactional())->toBeTrue();
        $migration->down(new Schema());
        expect(fn () => $db->transactional(static function (Connection $db) use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        }))->toThrow(DriverException::class, 'Identity history exists');
        expect($db->fetchOne('SELECT id FROM public.identity_account WHERE id = ?', [$account]))->toBe($account);
    } finally {
        $db->rollBack();
    }
});
