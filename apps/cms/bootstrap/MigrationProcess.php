<?php

declare(strict_types=1);

namespace EventHub\Cms\Bootstrap;

final class MigrationProcess
{
    /** @param list<string> $command */
    public static function run(array $command): int
    {
        // ConsoleOutput writes directly to STDOUT, bypassing PHP output buffering.
        $process = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) {
            fwrite(STDERR, "Migration operation failed; raw output withheld\n");

            return 1;
        }
        fwrite(STDOUT, "Migration operation completed\n");

        return 0;
    }
}
