<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

it('cleans expired sessions while preserving live sessions', function (): void {
    $kernel = self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $expired = bin2hex(random_bytes(16));
    $live = bin2hex(random_bytes(16));
    foreach ([$expired => time() - 60, $live => time() + 3600] as $id => $expiry) {
        $db->executeStatement('INSERT INTO public.sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES (?, ?, ?, ?)', [$id, '', $expiry, time()]);
    }
    try {
        $tester = new CommandTester((new Application($kernel))->find('app:sessions:cleanup'));
        expect($tester->execute([]))->toBe(0);
        expect($db->fetchOne('SELECT COUNT(*) FROM public.sessions WHERE sess_id = ?', [$expired]))->toBe(0);
        expect($db->fetchOne('SELECT COUNT(*) FROM public.sessions WHERE sess_id = ?', [$live]))->toBe(1);
        expect($tester->getDisplay())->not->toContain($expired, $live);
    } finally {
        $db->executeStatement('DELETE FROM public.sessions WHERE sess_id IN (?, ?)', [$expired, $live]);
    }
});
