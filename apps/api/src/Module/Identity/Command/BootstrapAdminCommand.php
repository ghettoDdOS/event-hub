<?php

declare(strict_types=1);

namespace App\Module\Identity\Command;

use App\Module\Identity\AccountId;
use App\Module\Identity\Service\AccountPermissions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:identity:bootstrap-admin', description: 'Grant the first administrator role to an existing verified active account')]
final class BootstrapAdminCommand extends Command
{
    public function __construct(private readonly AccountPermissions $permissions)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('account', InputArgument::REQUIRED, 'EventHub account UUID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $account = $input->getArgument('account');
        if (!\is_string($account) || !AccountId::isValid($account)) {
            $output->writeln('Invalid account identifier.');

            return Command::INVALID;
        }
        try {
            $granted = $this->permissions->bootstrapAdmin(strtolower($account));
        } catch (\Throwable) {
            $output->writeln('identity_admin_bootstrap_failed');

            return Command::FAILURE;
        }
        if (!$granted) {
            $output->writeln('Bootstrap unavailable or account ineligible.');

            return Command::FAILURE;
        }
        $output->writeln('First administrator role granted.');

        return Command::SUCCESS;
    }
}
