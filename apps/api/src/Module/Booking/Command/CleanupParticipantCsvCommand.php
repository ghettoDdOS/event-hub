<?php

declare(strict_types=1);

namespace App\Module\Booking\Command;

use App\Module\Booking\Service\ParticipantCsvExportCleanup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:booking:cleanup-participant-csv', description: 'Remove expired participant CSV files and abandoned private artifacts')]
final class CleanupParticipantCsvCommand extends Command implements SignalableCommandInterface
{
    private bool $stopping = false;

    public function __construct(private readonly ParticipantCsvExportCleanup $cleanup)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('loop', null, InputOption::VALUE_NONE, 'Clean bounded batches every minute until stopped');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $loop = true === $input->getOption('loop');
        do {
            $next = hrtime(true) + 60_000_000_000;
            try {
                $count = $this->cleanup->run();
                $output->writeln("Cleaned $count participant CSV artifacts.");
            } catch (\Throwable) {
                $output->writeln('participant_csv_cleanup_unavailable');
                if (!$loop) {
                    return Command::FAILURE;
                }
            }
            while ($loop && !$this->stopping && hrtime(true) < $next) {
                usleep(50_000);
            }
        } while ($loop && !$this->stopping);

        return Command::SUCCESS;
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        return [\SIGTERM, \SIGINT];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopping = true;

        return false;
    }
}
