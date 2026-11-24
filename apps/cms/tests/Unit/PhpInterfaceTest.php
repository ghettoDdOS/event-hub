<?php

declare(strict_types=1);

it('boots the PHP interface without Composer in an isolated fresh checkout', function (): void {
    $root = sys_get_temp_dir() . '/eh-init-' . bin2hex(random_bytes(6));
    mkdir($root . '/local/php_interface', 0755, true);
    $init = $root . '/local/php_interface/init.php';
    copy(__DIR__ . '/../../local/php_interface/init.php', $init);
    $migration = $root . '/migrations.php';
    copy(__DIR__ . '/../../bootstrap/migrations.php', $migration);
    try {
        $process = proc_open(
            [PHP_BINARY, '-d', 'open_basedir=' . $root, '-d', 'display_errors=0', '-r', 'set_error_handler(static fn () => true); require $argv[1]; echo "booted";', $init],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        expect(is_resource($process))->toBeTrue();
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0)
            ->and($stdout)->toBe('booted')
            ->and($stderr)->toBe('');
        $process = proc_open(
            [PHP_BINARY, '-d', 'open_basedir=' . $root, '-d', 'display_errors=0', '-r',
                'set_error_handler(static fn () => true); $script = $argv[1]; $argv = [$script, "up"]; require $script;', $migration],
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
            ->and($stderr)->toBe("Prepare locked Composer dependencies before running migrations\n");
    } finally {
        unlink($migration);
        unlink($init);
        rmdir(dirname($init));
        rmdir($root . '/local');
        rmdir($root);
    }
});
