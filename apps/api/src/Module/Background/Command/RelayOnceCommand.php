<?php

declare(strict_types=1);

namespace App\Module\Background\Command;

use App\Module\Background\Repository\Outbox;
use App\Module\Background\Service\Relay;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:background:relay-once', description: 'Publish due background intents in bounded batches')]
final class RelayOnceCommand extends Command implements SignalableCommandInterface
{
    private bool $stopping = false;

    public function __construct(private readonly Outbox $outbox, private readonly Relay $relay)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('loop', null, InputOption::VALUE_NONE, 'Poll until stopped, with one claim in flight');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $loop = true === $input->getOption('loop');
        $owner = 'relay-'.bin2hex(random_bytes(12));
        do {
            [$status, $claimed] = $this->publishBatch($owner, $loop ? 1 : 10, $output, $loop);
            if (!$loop) {
                return $status;
            }
            if (!$this->stopping && (Command::SUCCESS !== $status || 0 === $claimed)) {
                usleep(Command::SUCCESS === $status ? 250_000 : 1_000_000);
            }
        } while (!$this->stopping);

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

    /** @return array{int, int} */
    private function publishBatch(string $owner, int $limit, OutputInterface $output, bool $loop): array
    {
        try {
            $claims = $this->outbox->claim($owner, $limit, 60);
            $published = 0;
            foreach ($claims as $claim) {
                if ($this->relay->publish($claim)) {
                    ++$published;
                }
            }
        } catch (\Throwable) {
            $output->writeln('background_relay_failed');

            return [Command::FAILURE, 0];
        }

        $claimed = \count($claims);
        if (!$loop || $claimed > 0) {
            $output->writeln(sprintf('Claimed %d; published %d.', $claimed, $published));
        }

        return [$claimed === $published ? Command::SUCCESS : Command::FAILURE, $claimed];
    }
}
