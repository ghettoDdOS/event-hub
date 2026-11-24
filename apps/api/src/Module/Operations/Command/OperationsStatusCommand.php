<?php

declare(strict_types=1);

namespace App\Module\Operations\Command;

use App\Module\Background\BackgroundDiagnostics;
use App\Module\Booking\BookingDiagnostics;
use App\Module\Content\SyncDiagnostics;
use App\Module\Payment\PaymentDiagnostics;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:operations:status', description: 'Show aggregate operational metrics without personal or provider data')]
final class OperationsStatusCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly BackgroundDiagnostics $background,
        private readonly BookingDiagnostics $booking,
        private readonly PaymentDiagnostics $finance,
        private readonly SyncDiagnostics $content,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $status = $this->db->transactional(function (): array {
                $this->db->executeStatement("SET LOCAL statement_timeout = '2s'");
                $this->db->executeStatement("SET LOCAL lock_timeout = '250ms'");

                return [
                    'background' => $this->background->status(),
                    'booking' => $this->booking->status(),
                    'finance' => $this->finance->status(),
                    'content' => $this->content->status(),
                ];
            });
            $output->writeln(json_encode($status, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        } catch (\Throwable) {
            $output->writeln('{"result":"storage_unavailable"}');

            return Command::FAILURE;
        }
    }
}
