<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

it('has the migrated PostgreSQL session table', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    expect($db->fetchOne("SELECT to_regclass('public.sessions')"))->toBe('sessions');
});

it('reads a session in a second independent handler and rejects expired context', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $id = bin2hex(random_bytes(16));
    $first = self::getContainer()->get(PdoSessionHandler::class);
    self::ensureKernelShutdown();
    self::bootKernel();
    $second = self::getContainer()->get(PdoSessionHandler::class);
    expect($first)->not->toBe($second);
    $oldSavePath = ini_set('session.save_path', '/nonexistent-eventhub-session-files');
    try {
        $first->open('', 'eventhub_session');
        $first->read($id);
        $first->write($id, 'shared-context');
        $first->close();
        expect((int) $db->fetchOne('SELECT sess_lifetime FROM public.sessions WHERE sess_id = ?', [$id]) - time())->toBeBetween(3599, 3601);
        $second->open('', 'eventhub_session');
        expect($second->read($id))->toBe('shared-context');
        $second->close();
        $db->executeStatement('UPDATE public.sessions SET sess_time = 1, sess_lifetime = 1 WHERE sess_id = ?', [$id]);
        $second->open('', 'eventhub_session');
        expect($second->read($id))->toBe('');
        $second->close();
    } finally {
        $first->close();
        $second->close();
        $db->executeStatement('DELETE FROM public.sessions WHERE sess_id = ?', [$id]);
        ini_set('session.save_path', $oldSavePath);
    }
});
