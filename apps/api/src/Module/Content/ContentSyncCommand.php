<?php

declare(strict_types=1);

namespace App\Module\Content;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:content:sync', description: 'Validate and atomically reconcile a full private CMS snapshot')]
final class ContentSyncCommand extends Command implements SignalableCommandInterface
{
    private bool $stopping = false;

    public function __construct(private readonly ContentSynchronizer $sync)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('loop', null, InputOption::VALUE_NONE, 'Poll every ten seconds until stopped')
            ->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'Worker lifetime in seconds (finish the current cycle)', '3600');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = $input->getOption('time-limit');
        if (!is_string($limit) || !ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 86400) {
            $output->writeln('Invalid time limit.');

            return Command::INVALID;
        }
        $loop = true === $input->getOption('loop');
        $expires = hrtime(true) + (int) $limit * 1_000_000_000;
        do {
            $next = hrtime(true) + 10_000_000_000;
            try {
                $result = $this->sync->once();
            } catch (\Throwable) {
                $result = 'storage_unavailable';
            }
            $output->writeln(json_encode(['result' => $result], JSON_THROW_ON_ERROR));
            if (!$loop) {
                return in_array($result, ['applied', 'unchanged', 'busy'], true) ? Command::SUCCESS : Command::FAILURE;
            }
            while (!$this->stopping && hrtime(true) < min($next, $expires)) {
                usleep(100000);
            }
        } while (!$this->stopping && hrtime(true) < $expires);

        return Command::SUCCESS;
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        return [SIGTERM, SIGINT];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopping = true;

        return false;
    }
}
