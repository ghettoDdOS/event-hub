<?php

declare(strict_types=1);

use App\Shared\Logging\TechnicalLogCleanup;

it('expires only dated technical journals beyond the configured UTC retention window', function (): void {
    $dir = sys_get_temp_dir().'/eventhub-technical-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $files = ['eventhub-2026-10-25.jsonl', 'eventhub-2026-10-26.jsonl', 'eventhub-2026-11-24.jsonl', 'eventhub-2026-02-30.jsonl', 'refund-2026-01-01.jsonl'];
    $link = $dir.'/eventhub-2026-01-01.jsonl';
    try {
        foreach ($files as $name) {
            file_put_contents($dir.'/'.$name, "{}\n");
        }
        symlink($dir.'/refund-2026-01-01.jsonl', $link);
        $now = new DateTimeImmutable('2026-11-25T00:30:00+03:00');
        expect((new TechnicalLogCleanup($dir, 30))->run($now))->toBe(1)
            ->and(is_file($dir.'/'.$files[0]))->toBeFalse()
            ->and(is_file($dir.'/'.$files[1]))->toBeTrue()
            ->and((new TechnicalLogCleanup($dir, 1))->run($now))->toBe(1)
            ->and(is_file($dir.'/'.$files[2]))->toBeTrue()
            ->and(is_file($dir.'/'.$files[3]))->toBeTrue()
            ->and(is_file($dir.'/'.$files[4]))->toBeTrue()
            ->and(is_link($link))->toBeTrue();
        expect(fn () => (new TechnicalLogCleanup($dir, 0))->run($now))->toThrow(InvalidArgumentException::class);
    } finally {
        foreach (array_map(static fn (string $file): string => $dir.'/'.$file, $files) as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        unlink($link);
        rmdir($dir);
    }
});
