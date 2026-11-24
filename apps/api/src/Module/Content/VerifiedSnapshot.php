<?php

declare(strict_types=1);

namespace App\Module\Content;

final readonly class VerifiedSnapshot
{
    /** @param resource $stream */
    public function __construct(
        public string $snapshotId,
        public string $checksum,
        public string $createdAt,
        private mixed $stream,
        private int $deadline,
    ) {
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function documents(): \Generator
    {
        rewind($this->stream);
        while (($line = fgets($this->stream)) !== false) {
            yield SnapshotSchema::object(json_decode($line, true, 32, JSON_THROW_ON_ERROR));
        }
    }

    public function remainingMilliseconds(): int
    {
        $remaining = (int) (($this->deadline - hrtime(true)) / 1e6);
        if ($remaining <= 0) {
            throw new SyncFailure('budget_exceeded');
        }

        return $remaining;
    }
}
