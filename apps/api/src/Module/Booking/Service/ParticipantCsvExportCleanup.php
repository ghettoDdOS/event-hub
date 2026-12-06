<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final readonly class ParticipantCsvExportCleanup
{
    public function __construct(private Connection $db, private ParticipantCsvStorage $storage, private ClockInterface $clock)
    {
    }

    public function run(): int
    {
        $now = $this->clock->now();
        $removed = $this->db->transactional(function () use ($now): int {
            $this->db->executeStatement("SET LOCAL lock_timeout = '1s'");
            $this->db->executeStatement("SET LOCAL statement_timeout = '3s'");
            $rows = $this->db->fetchAllAssociative(<<<'SQL'
                SELECT id, artifact_key FROM public.participant_csv_export
                WHERE expires_at <= ? AND artifact_key IS NOT NULL
                ORDER BY expires_at, id LIMIT 100 FOR UPDATE SKIP LOCKED
                SQL, [$now->format('Y-m-d H:i:s.uP')]);
            foreach ($rows as $row) {
                if (!\is_string($row['id']) || !\is_string($row['artifact_key'])) {
                    throw new \UnexpectedValueException('Invalid participant CSV cleanup record.');
                }
                $this->storage->remove($row['artifact_key']);
                $this->db->executeStatement("UPDATE public.participant_csv_export SET status = 'expired', artifact_key = NULL WHERE id = ?", [$row['id']]);
            }

            return \count($rows);
        });
        foreach ($this->storage->oldArtifacts($now->sub(new \DateInterval('PT24H'))) as $key) {
            if ($removed >= 200) {
                break;
            }
            if (false !== $this->db->fetchOne('SELECT 1 FROM public.participant_csv_export WHERE artifact_key = ?', [$key])) {
                continue;
            }
            $this->storage->remove($key);
            ++$removed;
        }

        return $removed;
    }
}
