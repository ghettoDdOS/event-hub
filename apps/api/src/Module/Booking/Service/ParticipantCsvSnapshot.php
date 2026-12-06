<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Booking\DTO\BookingRejected;
use Doctrine\DBAL\Connection;

final readonly class ParticipantCsvSnapshot
{
    public function __construct(private Connection $db)
    {
    }

    public function generate(string $eventId, ?string $status): string
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT delivery_email, display_name, confirmed_at, status
            FROM public.booking_registration WHERE event_id = ?
            SQL.(null === $status ? '' : ' AND status = ?').' ORDER BY created_at, id LIMIT 15001',
            null === $status ? [$eventId] : [$eventId, $status],
        );
        if (\count($rows) > 15000) {
            throw new BookingRejected('EXPORT_TOO_LARGE');
        }
        $stream = fopen('php://temp', 'w+b');
        if (false === $stream) {
            throw new \RuntimeException('Participant CSV serialization unavailable.');
        }
        try {
            if (3 !== fwrite($stream, "\xEF\xBB\xBF")) {
                throw new \RuntimeException('Participant CSV serialization failed.');
            }
            self::row($stream, ['e-mail', 'имя', 'дата записи', 'статус записи']);
            foreach ($rows as $row) {
                $confirmed = $row['confirmed_at'];
                self::row($stream, [
                    self::safeCell(self::text($row, 'delivery_email')),
                    self::safeCell(self::text($row, 'display_name')),
                    null === $confirmed ? '' : (new \DateTimeImmutable(self::text($row, 'confirmed_at')))
                        ->setTimezone(new \DateTimeZone('Europe/Moscow'))->format(\DateTimeInterface::ATOM),
                    match ($row['status']) {
                        'confirmed' => 'Подтверждена',
                        'cancelled' => 'Отменена',
                        'held' => 'Бронь',
                        'expired' => 'Истекла',
                        default => throw new \UnexpectedValueException('Invalid participant CSV status.'),
                    },
                ]);
            }
            rewind($stream);
            $csv = stream_get_contents($stream);

            return false === $csv ? throw new \RuntimeException('Participant CSV serialization failed.') : $csv;
        } finally {
            fclose($stream);
        }
    }

    private static function safeCell(string $value): string
    {
        return 1 === preg_match('/\A(?:[=+\-@\t\r\n]|\s+[=+\-@])/u', $value) ? "'".$value : $value;
    }

    /**
     * @param resource     $stream
     * @param list<string> $fields
     */
    private static function row($stream, array $fields): void
    {
        if (false === fputcsv($stream, $fields, ',', '"', '', "\r\n")) {
            throw new \RuntimeException('Participant CSV serialization failed.');
        }
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $key): string
    {
        return \is_string($row[$key] ?? null) ? $row[$key] : throw new \UnexpectedValueException('Invalid participant CSV field.');
    }
}
