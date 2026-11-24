<?php

declare(strict_types=1);

namespace App\Module\Notification\Command;

use App\Module\Notification\Service\ExpiredProofCleanup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:notifications:expire-proofs', description: 'Erase expired notification proof payloads in a bounded batch')]
final class ExpireProofDeliveriesCommand extends Command
{
    public function __construct(private readonly ExpiredProofCleanup $cleanup)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $erased = $this->cleanup->run();
        } catch (\Throwable) {
            $output->writeln('notification_proof_cleanup_failed');

            return Command::FAILURE;
        }
        $output->writeln(sprintf('Erased %d expired proof payloads.', $erased));

        return Command::SUCCESS;
    }
}
