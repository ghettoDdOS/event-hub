<?php

declare(strict_types=1);

namespace App\Module\Identity\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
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
        $enabled = getenv('EVENTHUB_INSTALL_FIXTURES');
        if (false === $enabled || 'no' === $enabled) {
            $output->writeln('EventHub fixture installation disabled.');

            return Command::SUCCESS;
        }
        if ('yes' !== $enabled) {
            $output->writeln('EVENTHUB_INSTALL_FIXTURES must be yes or no.');

            return Command::INVALID;
        }

        $password = getenv('EVENTHUB_FIXTURE_PASSWORD');
        if (false === $password || \strlen($password) < 16) {
            $output->writeln('EVENTHUB_FIXTURE_PASSWORD must contain at least 16 bytes.');

            return Command::INVALID;
        }

        $accounts = [
            ['abe36213-f64a-42c6-aa1d-69ca2628a7bb', 'fixture-participant@example.test', 'Fixture Participant', ['participant'], false],
            ['c5192952-14de-4c10-852e-a960b52252fc', 'fixture-organizer@example.test', 'Fixture Organizer', ['participant', 'organizer'], false],
            ['fd4b5fd2-dca2-4427-b9f3-04a779648560', 'fixture-admin@example.test', 'Fixture Administrator', ['participant', 'admin'], false],
            ['0531142b-4279-4740-b748-60fce1a25de8', 'fixture-employee@example.test', 'Fixture Employee', ['participant'], true],
        ];

        try {
            $hash = password_hash($password, PASSWORD_ARGON2ID);
            $this->db->transactional(static function (Connection $db) use ($accounts, $hash): void {
                foreach ($accounts as [$id, $email, $name, $roles, $employee]) {
                    $inserted = $db->fetchOne(<<<'SQL'
                        INSERT INTO public.identity_account
                            (id, email_key, delivery_email, display_name, password_hash, locale, email_verified_at, employee)
                        VALUES (?, ?, ?, ?, ?, 'en', statement_timestamp(), ?)
                        ON CONFLICT DO NOTHING
                        RETURNING id
                        SQL, [$id, $email, $email, $name, $hash, $employee], [5 => ParameterType::BOOLEAN]);
                    if (false === $inserted) {
                        // The fixed UUID establishes ownership; a matching email alone does not.
                        if ($id !== $db->fetchOne('SELECT id FROM public.identity_account WHERE email_key = ?', [$email])) {
                            throw new \DomainException();
                        }
                        continue;
                    }
                    foreach ($roles as $role) {
                        $db->executeStatement('INSERT INTO public.identity_account_role (account_id, role) VALUES (?, ?)', [$id, $role]);
                    }
                }
            });
        } catch (\DomainException) {
            $output->writeln('EventHub fixture account conflict; no fixture changes applied.');

            return Command::FAILURE;
        } catch (\Throwable) {
            $output->writeln('EventHub fixture account installation failed.');

            return Command::FAILURE;
        }

        $output->writeln('EventHub fixture accounts ready.');

        return Command::SUCCESS;
    }
}
