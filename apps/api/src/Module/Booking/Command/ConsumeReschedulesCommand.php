<?php

declare(strict_types=1);

namespace App\Module\Booking\Command;

use App\Module\Background\Service\Consumer;
use App\Module\Booking\Service\FanoutReschedule;
use App\Module\Booking\Service\ParticipantCsvExportWorker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:booking:consume-reschedules', description: 'Process shared jobs: reschedule fanout and participant CSV exports')]
final class ConsumeReschedulesCommand extends Command
{
    public function __construct(
        private readonly Consumer $consumer,
        private readonly FanoutReschedule $fanout,
        private readonly ParticipantCsvExportWorker $exports,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Process at most one delivery');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $worker = 'reschedules-'.bin2hex(random_bytes(12));
            $handlers = $this->fanout->handlers() + $this->exports->handlers();
            if (true === $input->getOption('once')) {
                $settled = $this->consumer->tick(FanoutReschedule::QUEUE, $worker, $handlers);
                $output->writeln($settled ? 'Reschedule delivery settled.' : 'No reschedule delivery settled.');
            } else {
                $this->consumer->run(FanoutReschedule::QUEUE, $worker, $handlers);
            }
        } catch (\Throwable) {
            $output->writeln('reschedule_consumer_unavailable');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
