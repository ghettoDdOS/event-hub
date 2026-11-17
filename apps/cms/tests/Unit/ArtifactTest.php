<?php

declare(strict_types=1);

use EventHub\Cms\Artifact;

require_once __DIR__ . '/../../bootstrap/Artifact.php';

it('rejects missing and altered distributions before extraction', function (): void {
    expect(fn() => Artifact::verify('/missing/start.tar.gz'))->toThrow(RuntimeException::class, 'not readable');
    $file = tempnam(sys_get_temp_dir(), 'cms-artifact-');
    try {
        file_put_contents($file, 'not the official distribution');
        expect(fn() => Artifact::verify($file))->toThrow(RuntimeException::class, 'SHA-256 mismatch');
    } finally {
        unlink($file);
    }
});
