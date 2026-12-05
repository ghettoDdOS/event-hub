<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Module\Booking\DTO\BookingRejected;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ParticipantCsvStorage
{
    public function __construct(
        #[Autowire('%env(default:booking.csv_directory:PARTICIPANT_CSV_DIRECTORY)%')] private string $directory,
    ) {
    }

    public function publish(#[\SensitiveParameter] string $csv): string
    {
        if (file_exists($this->directory) && !is_dir($this->directory)) {
            throw new \RuntimeException('participant_csv_storage_unavailable');
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('participant_csv_storage_unavailable');
        }
        $key = bin2hex(random_bytes(16)).'.csv';
        $partial = $this->directory.'/'.$key.'.part';
        $stream = @fopen($partial, 'xb');
        if (false === $stream) {
            throw new \RuntimeException('participant_csv_storage_unavailable');
        }
        try {
            if (!@chmod($partial, 0600)) {
                throw new \RuntimeException('participant_csv_storage_unavailable');
            }
            $offset = 0;
            while ($offset < \strlen($csv)) {
                $written = @fwrite($stream, substr($csv, $offset));
                if (false === $written || 0 === $written) {
                    throw new \RuntimeException('participant_csv_storage_unavailable');
                }
                $offset += $written;
            }
            if (!@fflush($stream) || !@fsync($stream)) {
                throw new \RuntimeException('participant_csv_storage_unavailable');
            }
        } finally {
            fclose($stream);
        }
        if (!@rename($partial, $this->directory.'/'.$key)) {
            throw new \RuntimeException('participant_csv_storage_unavailable');
        }

        return $key;
    }

    /** @return resource */
    public function open(string $key)
    {
        $path = $this->path($key);
        if (is_link($path) || !is_file($path)) {
            throw new BookingRejected('EXPORT_FILE_UNAVAILABLE');
        }
        $stream = @fopen($path, 'rb');
        if (false === $stream) {
            throw new BookingRejected('EXPORT_FILE_UNAVAILABLE');
        }

        return $stream;
    }

    public function remove(string $key): void
    {
        if (!is_dir($this->directory)) {
            throw new \RuntimeException('participant_csv_storage_unavailable');
        }
        $path = $this->path($key);
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (!@unlink($path)) {
            clearstatcache(true, $path);
            if (file_exists($path) || is_link($path)) {
                throw new \RuntimeException('participant_csv_cleanup_unavailable');
            }
        }
    }

    /** @return \Generator<int, string> */
    public function oldArtifacts(\DateTimeImmutable $cutoff): \Generator
    {
        if (!is_dir($this->directory) && !file_exists($this->directory)) {
            return;
        }
        if (is_link($this->directory)) {
            throw new \RuntimeException('participant_csv_storage_unavailable');
        }
        foreach (new \DirectoryIterator($this->directory) as $file) {
            if ($file->isLink() || !$file->isFile()
                || 1 !== preg_match('/\A[0-9a-f]{32}\.csv(?:\.part)?\z/', $file->getFilename())
                || $file->getMTime() > $cutoff->getTimestamp()) {
                continue;
            }
            yield $file->getFilename();
        }
    }

    private function path(string $key): string
    {
        if (1 !== preg_match('/\A[0-9a-f]{32}\.csv(?:\.part)?\z/', $key) || is_link($this->directory)) {
            throw new \RuntimeException('participant_csv_storage_unavailable');
        }

        return $this->directory.'/'.$key;
    }
}
