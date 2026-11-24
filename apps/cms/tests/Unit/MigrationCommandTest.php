<?php

declare(strict_types=1);

it('rejects unsupported migration commands before loading CMS or touching files', function (array $arguments): void {
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../../bootstrap/migrations.php', ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    expect(is_resource($process))->toBeTrue();
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(1)
        ->and($stdout)->toBe('')
        ->and($stderr)->not->toContain('Stack trace', 'Password', '/var/www/html/bitrix/');
})->with([
    'create is not a runtime command' => [['create']],
    'down is not an ordinary rollback' => [['down']],
    'extra arguments are not delegated' => [['install', '--force']],
]);
