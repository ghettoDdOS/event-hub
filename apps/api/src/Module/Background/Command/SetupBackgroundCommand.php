<?php

declare(strict_types=1);

namespace App\Module\Background\Command;

use App\Integration\Messaging\BackgroundAmqp;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:background:setup', description: 'Declare the durable background exchange, queues and bindings')]
final class SetupBackgroundCommand extends Command
{
    public function __construct(private readonly BackgroundAmqp $amqp)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->amqp->setup();
        } catch (\Throwable) {
            $output->writeln('background_topology_failed');

            return Command::FAILURE;
        }
        $output->writeln('Background topology ready.');

        return Command::SUCCESS;
    }
}
