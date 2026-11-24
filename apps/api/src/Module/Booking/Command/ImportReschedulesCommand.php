<?php

declare(strict_types=1);

namespace App\Module\Booking\Command;

use App\Module\Booking\Service\ImportReschedules;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:booking:import-reschedules', description: 'Import one bounded page of committed Content reschedules')]
final class ImportReschedulesCommand extends Command
{
    public function __construct(private readonly ImportReschedules $import)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('limit', InputArgument::OPTIONAL, 'Maximum transitions to import (1-100)', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = $input->getArgument('limit');
        if (!\is_string($limit) || !preg_match('/\A(?:[1-9][0-9]?|100)\z/', $limit)) {
            $output->writeln('booking_reschedule_invalid_limit');

            return Command::INVALID;
        }

        try {
            $imported = $this->import->once((int) $limit);
        } catch (\Throwable) {
            $output->writeln('booking_reschedule_import_failed');

            return Command::FAILURE;
        }
        $output->writeln("Imported $imported reschedule intents.");

        return Command::SUCCESS;
    }
}
