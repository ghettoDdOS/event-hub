<?php

declare(strict_types=1);

namespace App\Module\Operations\Command;

use App\Shared\Logging\TechnicalLogCleanup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:operations:logs-cleanup', description: 'Expire only dated technical JSON journals')]
final class CleanupTechnicalLogsCommand extends Command
{
    public function __construct(private readonly TechnicalLogCleanup $cleanup)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $count = $this->cleanup->run(new \DateTimeImmutable());
            $output->writeln(sprintf('{"removed":%d}', $count));

            return Command::SUCCESS;
        } catch (\Throwable) {
            $output->writeln('{"result":"technical_log_cleanup_failed"}');

            return Command::FAILURE;
        }
    }
}
