<?php

declare(strict_types=1);

namespace App\Module\Booking\Command;

use App\Module\Booking\Service\ScheduleBookingExpiry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:booking:schedule-expiry', description: 'Enqueue bounded batches of due booking holds')]
final class ScheduleBookingExpiryCommand extends Command implements SignalableCommandInterface
{
    private bool $stopping = false;

    public function __construct(private readonly ScheduleBookingExpiry $scheduler)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('loop', null, InputOption::VALUE_NONE, 'Poll every second until stopped');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $loop = true === $input->getOption('loop');
        do {
            $next = hrtime(true) + 1_000_000_000;
            try {
                $count = $this->scheduler->once(100);
                if (!$loop || $count > 0) {
                    $output->writeln("Scheduled $count expiry tasks.");
                }
            } catch (\Throwable) {
                $output->writeln('booking_expiry_schedule_unavailable');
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
