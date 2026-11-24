<?php

declare(strict_types=1);

use App\Module\Content\SyncLease;
use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Process;

function contentMigration(string $version, string $direction): Process
{
    $process = new Process([PHP_BINARY, 'bin/console', 'doctrine:migrations:execute',
        'DoctrineMigrations\\Version'.$version, '--'.$direction, '--no-interaction', '--env=test'], dirname(__DIR__, 2));
    $process->setTimeout(15);
    $process->run();

    return $process;
}

it('supports down and up before any snapshot has been accepted', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->fetchOne('SELECT generation FROM content_sync_state WHERE id=1'))->toBe(0);
    try {
        expect(contentMigration('20261123121000', 'down')->getExitCode())->toBe(0);
        expect(contentMigration('20261123120500', 'down')->getExitCode())->toBe(0);
        expect($db->fetchOne("SELECT to_regclass('public.content_document')"))->toBeNull();
    } finally {
        $up = new Process([PHP_BINARY, 'bin/console', 'doctrine:migrations:migrate', '--no-interaction', '--env=test'], dirname(__DIR__, 2));
        $up->mustRun();
    }
    expect($db->fetchOne('SELECT generation FROM content_sync_state WHERE id=1'))->toBe(0)
        ->and($db->fetchOne('SELECT count(*) FROM content_outbox'))->toBe(0);
});

it('refuses rollback while a sync owns the cycle even before its first insert', function (string $version, string $table): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $lease = SyncLease::acquire($db);
    expect($lease)->not->toBeNull();
    try {
        $down = contentMigration($version, 'down');
        expect($down->getExitCode())->not->toBe(0)
            ->and($db->fetchOne("SELECT to_regclass('public.$table')"))->toBe($table);
        $lease->assertOwner($db);
    } finally {
        $lease->release();
        $up = new Process([PHP_BINARY, 'bin/console', 'doctrine:migrations:migrate', '--no-interaction', '--env=test'], dirname(__DIR__, 2));
        $up->mustRun();
    }
})->with([
    ['20261123121000', 'content_outbox'],
    ['20261123120500', 'content_document'],
]);

it('preserves accepted generations and reschedule history when rollback is requested', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $db->executeStatement('UPDATE content_sync_state SET generation=1 WHERE id=1');
    $db->executeStatement("INSERT INTO content_outbox (generation,event_id,previous_start,new_start)
        VALUES (1,'00000000-0000-4000-8000-000000000003','2030-01-01T12:00:00Z','2030-01-02T12:00:00Z')");
    try {
        expect(contentMigration('20261123121000', 'down')->getExitCode())->not->toBe(0);
        expect(contentMigration('20261123120500', 'down')->getExitCode())->not->toBe(0);
        expect($db->fetchOne('SELECT generation FROM content_sync_state WHERE id=1'))->toBe(1)
            ->and($db->fetchOne('SELECT count(*) FROM content_outbox'))->toBe(1);
    } finally {
        $db->executeStatement('DELETE FROM content_outbox');
        $db->executeStatement('UPDATE content_sync_state SET generation=0 WHERE id=1');
    }
});
