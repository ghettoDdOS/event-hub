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

#[AsCommand(name: 'app:identity:set-employee', description: 'Set the employee cohort explicitly without granting system roles')]
final class SetEmployeeCommand extends Command
{
    public function __construct(private readonly AccountPermissions $permissions)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('account', InputArgument::REQUIRED, 'EventHub account UUID')
            ->addArgument('state', InputArgument::REQUIRED, 'enable or disable');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $account = $input->getArgument('account');
        $state = $input->getArgument('state');
        if (!\is_string($account) || !AccountId::isValid($account) || !\in_array($state, ['enable', 'disable'], true)) {
            $output->writeln('Invalid account identifier or employee state.');

            return Command::INVALID;
        }
        try {
            $updated = $this->permissions->setEmployee(strtolower($account), 'enable' === $state);
        } catch (\Throwable) {
            $output->writeln('identity_employee_change_failed');

            return Command::FAILURE;
        }
        if (!$updated) {
            $output->writeln('Account not found.');

            return Command::FAILURE;
        }
        $output->writeln('Employee state applied.');

        return Command::SUCCESS;
    }
}
