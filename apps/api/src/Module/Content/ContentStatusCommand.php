<?php

declare(strict_types=1);

namespace App\Module\Content;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:content:status', description: 'Show safe synchronization metadata, never content or credentials')]
final class ContentStatusCommand extends Command
{
    public function __construct(private readonly SyncDiagnostics $diagnostics)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $output->writeln(json_encode($this->diagnostics->status(), JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        } catch (\Throwable) {
            $output->writeln('{"result":"storage_unavailable"}');

            return Command::FAILURE;
        }
    }
}
