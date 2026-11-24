<?php

declare(strict_types=1);

namespace App\Module\Notification\Command;

use App\Module\Background\Service\Consumer;
use App\Module\Notification\Service\NotificationSender;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:notifications:consume', description: 'Consume only the durable notification queue')]
final class ConsumeNotificationsCommand extends Command
{
    public function __construct(private readonly Consumer $consumer, private readonly NotificationSender $sender)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Attempt one delivery and exit');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $owner = 'notification-'.bin2hex(random_bytes(12));
            $handlers = $this->sender->handlers();
            if (true === $input->getOption('once')) {
                $settled = $this->consumer->tick(NotificationSender::QUEUE, $owner, $handlers);
                $output->writeln($settled ? 'Notification delivery settled.' : 'No notification delivery settled.');
            } else {
                $this->consumer->run(NotificationSender::QUEUE, $owner, $handlers);
            }
        } catch (\Throwable) {
            $output->writeln('notification_consumer_failed');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
