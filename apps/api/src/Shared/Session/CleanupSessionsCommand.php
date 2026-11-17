<?php

declare(strict_types=1);

namespace App\Shared\Session;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'app:sessions:cleanup', description: 'Delete expired PostgreSQL sessions in bounded batches')]
final class CleanupSessionsCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        #[Autowire('%env(int:SESSION_CLEANUP_BATCH_SIZE)%')]
        private readonly int $batchSize,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->batchSize < 1 || $this->batchSize > 10000) {
            $output->writeln('SESSION_CLEANUP_BATCH_SIZE must be between 1 and 10000.');

            return Command::INVALID;
        }

        $deleted = $this->connection->transactional(function (Connection $db): int|string {
            $db->executeStatement("SET LOCAL lock_timeout = '3s'");
            $db->executeStatement("SET LOCAL statement_timeout = '10s'");

            return $db->executeStatement(
                'DELETE FROM public.sessions WHERE sess_id IN (SELECT sess_id FROM public.sessions WHERE sess_lifetime < :now ORDER BY sess_lifetime LIMIT :batch FOR UPDATE SKIP LOCKED)',
                ['now' => time(), 'batch' => $this->batchSize],
                ['now' => \Doctrine\DBAL\ParameterType::INTEGER, 'batch' => \Doctrine\DBAL\ParameterType::INTEGER],
            );
        });
        $output->writeln(sprintf('Deleted %s expired sessions.', $deleted));

        return Command::SUCCESS;
    }
}
