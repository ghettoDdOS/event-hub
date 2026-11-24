<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

final class BookingSnapshotRace
{
    /**
     * @param array<string, mixed> $input
     *
     * @return array{sync: string, booking: array<string, mixed>}
     */
    public static function run(
        Connection $observer,
        string $owner,
        string $event,
        string $laterEvent,
        bool $applyFirst,
        array $input,
        string $key,
        string $syncMode,
    ): array {
        if ($observer->isTransactionActive() || $event !== ($input['eventId'] ?? null)
            || ($applyFirst && strcmp($event, $laterEvent) >= 0)) {
            throw new \LogicException('Invalid booking race setup.');
        }
        $bookingInput = new InputStream();
        $syncInput = new InputStream();
        $cwd = dirname(__DIR__, 2);
        $booking = new Process([PHP_BINARY, 'tests/Support/booking-process.php', $owner, $key, 'barrier'], $cwd, input: $bookingInput, timeout: 10);
        $sync = new Process([PHP_BINARY, 'tests/Support/content-handoff-probe.php', $syncMode], $cwd, input: $syncInput, timeout: 10);
        $payload = json_encode($input, JSON_THROW_ON_ERROR)."\n";

        try {
            $bookingPid = self::start($booking);
            $syncPid = self::start($sync, json: true);
            $observerPid = (int) $observer->fetchOne('SELECT pg_backend_pid()');
            $observer->beginTransaction();
            $observer->executeStatement("SET LOCAL lock_timeout = '1s'");

            // Observe the complete wait chain before releasing either barrier.
            if ($applyFirst) {
                self::requireRow($observer->fetchOne("SELECT id FROM content_document WHERE id=? AND kind='event' FOR UPDATE", [$laterEvent]));
                $syncInput->write("apply\n");
                self::waitForBlocker($observer, $sync, $syncPid, $observerPid);
                $bookingInput->write($payload);
                self::waitForBlocker($observer, $booking, $bookingPid, $syncPid);
            } else {
                self::requireRow($observer->fetchOne('SELECT id FROM identity_account WHERE id=? FOR UPDATE', [$owner]));
                $bookingInput->write($payload);
                self::waitForBlocker($observer, $booking, $bookingPid, $observerPid);
                $syncInput->write("apply\n");
                self::waitForBlocker($observer, $sync, $syncPid, $bookingPid);
            }
            $observer->commit();
            $bookingInput->close();
            $syncInput->close();

            $syncResult = self::result($sync);
            $bookingResult = json_decode(self::result($booking), true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($bookingResult)) {
                throw new \RuntimeException('Booking race worker returned an invalid result.');
            }

            return ['sync' => $syncResult, 'booking' => $bookingResult];
        } finally {
            try {
                $booking->stop(0);
                $sync->stop(0);
                $bookingInput->close();
                $syncInput->close();
            } finally {
                if ($observer->isTransactionActive()) {
                    $observer->rollBack();
                }
            }
        }
    }

    private static function requireRow(mixed $id): void
    {
        if (!is_string($id)) {
            throw new \RuntimeException('Race barrier row does not exist.');
        }
    }

    private static function start(Process $worker, bool $json = false): int
    {
        $worker->start();
        $worker->waitUntil(static fn (string $type, string $output): bool => Process::OUT === $type && str_contains($output, "\n"));
        $line = explode("\n", $worker->getOutput(), 2)[0];
        $pid = $json ? (json_decode($line, true, flags: JSON_THROW_ON_ERROR)['pid'] ?? null) : $line;
        if (!is_scalar($pid) || !ctype_digit((string) $pid) || (int) $pid < 1) {
            throw new \RuntimeException('Race worker did not report a PostgreSQL PID.');
        }

        return (int) $pid;
    }

    private static function waitForBlocker(Connection $observer, Process $worker, int $pid, int $blocker): void
    {
        $deadline = hrtime(true) + 400_000_000;
        do {
            if (!$worker->isRunning()) {
                break;
            }
            if (true === $observer->fetchOne('SELECT CAST(? AS int) = ANY(pg_blocking_pids(CAST(? AS int)))', [$blocker, $pid])) {
                return;
            }
            usleep(2000);
        } while (hrtime(true) < $deadline);

        throw new \RuntimeException('Expected PostgreSQL blocker was not observed.');
    }

    private static function result(Process $worker): string
    {
        if (0 !== $worker->wait()) {
            throw new \RuntimeException('Race worker failed.');
        }

        return trim(explode("\n", $worker->getOutput(), 2)[1] ?? '');
    }
}
