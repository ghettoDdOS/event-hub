<?php

declare(strict_types=1);

namespace App\Module\Payment\Command;

use App\Module\Background\Service\Consumer;
use App\Module\Payment\Service\CreatePayment;
use App\Module\Payment\Service\ReconcileGatewayEvent;
use App\Module\Payment\Service\RefundPayment;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:payments:consume', description: 'Run payment creation, refund and reconciliation handlers')]
final class ConsumePaymentsCommand extends Command
{
    public function __construct(
        private readonly Consumer $consumer,
        private readonly CreatePayment $creation,
        private readonly RefundPayment $refunds,
        private readonly ReconcileGatewayEvent $reconciliation,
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
            $worker = 'payment-'.bin2hex(random_bytes(12));
            $handlers = $this->creation->handlers() + $this->refunds->handlers() + $this->reconciliation->handlers();
            if (true === $input->getOption('once')) {
                $settled = $this->consumer->tick(CreatePayment::QUEUE, $worker, $handlers);
                $output->writeln($settled ? 'Payment delivery settled.' : 'No payment delivery settled.');
            } else {
                $this->consumer->run(CreatePayment::QUEUE, $worker, $handlers);
            }
        } catch (\Throwable) {
            $output->writeln('payment_consumer_unavailable');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
