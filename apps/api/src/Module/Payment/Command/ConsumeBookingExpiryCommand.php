<?php

declare(strict_types=1);

namespace App\Module\Payment\Command;

use App\Module\Background\Service\Consumer;
use App\Module\Payment\Service\ExpireBooking;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:booking:consume-expiry', description: 'Run the dedicated expiry consumer')]
final class ConsumeBookingExpiryCommand extends Command
{
    public function __construct(private readonly Consumer $consumer, private readonly ExpireBooking $expiry)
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
            $worker = 'expiry-'.bin2hex(random_bytes(12));
            if (true === $input->getOption('once')) {
                $settled = $this->consumer->tick(ExpireBooking::QUEUE, $worker, $this->expiry->handlers());
                $output->writeln($settled ? 'Expiry delivery settled.' : 'No expiry delivery settled.');
            } else {
                $this->consumer->run(ExpireBooking::QUEUE, $worker, $this->expiry->handlers());
            }
        } catch (\Throwable) {
            $output->writeln('booking_expiry_consumer_unavailable');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
