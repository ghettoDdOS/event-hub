<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class Runtime
{
    /** @return array{code: int, output: string, errors: string} */
    public static function cli(string $action, array $environment = []): array
    {
        return self::run('/app/bootstrap/cms.php', [$action], $environment);
    }

    /** @return array{code: int, output: string, errors: string} */
    public static function run(string $script, array $arguments = [], array $environment = []): array
    {
        if (class_exists(\EventHub\Content\ContentLock::class)) {
            \EventHub\Content\ContentLock::finish();
        }
        $process = proc_open(
            [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'opcache.revalidate_freq=0', '-d', 'memory_limit=512M', $script, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: array_replace(getenv(), $environment),
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start CMS test subprocess');
        }
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'output' => $output, 'errors' => $errors];
    }
}
