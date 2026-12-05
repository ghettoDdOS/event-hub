<?php

declare(strict_types=1);

namespace App\Module\Identity\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:fixtures:install', description: 'Install the deterministic local EventHub fixture accounts')]
final class InstallFixturesCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $password = getenv('EVENTHUB_FIXTURE_PASSWORD');
        if (false === $password || strlen($password) < 16) {
            $output->writeln('EVENTHUB_FIXTURE_PASSWORD must contain at least 16 characters.');

            return Command::INVALID;
        }

        $accounts = [
            ['fixture-participant@example.test', 'Fixture Participant', ['participant']],
            ['fixture-organizer@example.test', 'Fixture Organizer', ['participant', 'organizer']],
            ['fixture-admin@example.test', 'Fixture Administrator', ['participant', 'admin']],
        ];
        $hash = password_hash($password, PASSWORD_ARGON2ID);

        $this->db->transactional(function () use ($accounts, $hash): void {
            foreach ($accounts as [$email, $name, $roles]) {
                $id = $this->db->fetchOne(
                    'SELECT id FROM public.identity_account WHERE email_key = ?',
                    [$email],
                );
                if (false === $id) {
                    $id = $this->db->fetchOne(<<<'SQL'
                        INSERT INTO public.identity_account
                            (email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
                        VALUES (?, ?, ?, ?, 'en', statement_timestamp())
                        RETURNING id
                        SQL, [$email, $email, $name, $hash]);
                }
                foreach ($roles as $role) {
                    $this->db->executeStatement(
                        'INSERT INTO public.identity_account_role (account_id, role) VALUES (?, ?) ON CONFLICT DO NOTHING',
                        [$id, $role],
                    );
                }
            }
        });

        $output->writeln('EventHub fixture accounts ready.');

        return Command::SUCCESS;
    }
}
