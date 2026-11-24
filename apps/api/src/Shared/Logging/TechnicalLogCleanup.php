<?php

declare(strict_types=1);

namespace App\Shared\Logging;

final readonly class TechnicalLogCleanup
{
    public function __construct(private string $directory, private int $retentionDays)
    {
    }

    public function run(\DateTimeImmutable $now): int
    {
        if ($this->retentionDays < 1 || $this->retentionDays > 3650) {
            throw new \InvalidArgumentException('Invalid technical log retention.');
        }
        $utc = new \DateTimeZone('UTC');
        $cutoff = $now->setTimezone($utc)->setTime(0, 0)->sub(new \DateInterval('P'.($this->retentionDays - 1).'D'))->format('Y-m-d');
        if (!is_dir($this->directory) && !file_exists($this->directory) && !is_link($this->directory)) {
            return 0;
        }
        if (is_link($this->directory)) {
            throw new \RuntimeException('Invalid technical log directory.');
        }
        $removed = 0;
        foreach (new \DirectoryIterator($this->directory) as $file) {
            if ($file->isLink() || !$file->isFile() || 1 !== preg_match('/\Aeventhub-(\d{4}-\d{2}-\d{2})\.jsonl\z/', $file->getFilename(), $parts)) {
                continue;
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $parts[1], $utc);
            if (false === $date || $date->format('Y-m-d') !== $parts[1] || $parts[1] >= $cutoff) {
                continue;
            }
            $path = $file->getPathname();
            if (@unlink($path)) {
                ++$removed;
            } else {
                clearstatcache(true, $path);
                if (file_exists($path) || is_link($path)) {
                    throw new \RuntimeException('Technical log cleanup failed.');
                }
            }
        }

        return $removed;
    }
}
