<?php

declare(strict_types=1);

namespace App\Module\Booking\Command;

use App\Module\Background\Service\Consumer;
use App\Module\Booking\Service\FanoutReschedule;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:booking:consume-reschedules', description: 'Fan out accepted reschedule transitions in bounded pages')]
final class ConsumeReschedulesCommand extends Command
{
    public function __construct(private readonly Consumer $consumer, private readonly FanoutReschedule $fanout)
    {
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
            if (true === $input->getOption('once')) {
                $settled = $this->consumer->tick(FanoutReschedule::QUEUE, $worker, $this->fanout->handlers());
                $output->writeln($settled ? 'Reschedule delivery settled.' : 'No reschedule delivery settled.');
            } else {
                $this->consumer->run(FanoutReschedule::QUEUE, $worker, $this->fanout->handlers());
            }
        } catch (\Throwable) {
            $output->writeln('reschedule_consumer_unavailable');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
