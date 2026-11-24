<?php

declare(strict_types=1);

namespace EventHub\Content;

final class ServiceProcess
{
    /** @param array<string, mixed> $arguments
     *  @return array<string, mixed>|string
     */
    public static function request(string $operation, array $arguments): array|string
    {
        $deadline = hrtime(true) + 1_800_000_000;
        $process = proc_open(
            [PHP_BINDIR . '/php', '-d', 'short_open_tag=1', '-d', 'opcache.revalidate_freq=0', '-d', 'memory_limit=512M', __DIR__ . '/service-worker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        try {
            fwrite($pipes[0], json_encode(['operation' => $operation, 'arguments' => $arguments], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            unset($pipes[0]);
            stream_set_blocking($pipes[1], false);
            $output = '';
            $exitCode = null;
            do {
                if (hrtime(true) >= $deadline) {
                    throw new ServiceProblem(503, 'CONTENT_NOT_READY');
                }
                $read = [$pipes[1]];
                $write = $except = [];
                if (stream_select($read, $write, $except, 0, 10000) === false) {
                    throw new ServiceProblem(503, 'CONTENT_NOT_READY');
                }
                $output .= stream_get_contents($pipes[1], 65536);
                if (strlen($output) > 12582912) {
                    throw new ServiceProblem(503, 'CONTENT_LIMIT_EXCEEDED');
                }
                $status = proc_get_status($process);
                if (!$status['running'] && $status['exitcode'] >= 0) {
                    $exitCode = $status['exitcode'];
                }
            } while ($status['running'] || !feof($pipes[1]));
            if ($exitCode !== 0) {
                throw new ServiceProblem(503, 'CONTENT_NOT_READY');
            }
            $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($result) || !array_key_exists('result', $result)) {
                $code = $result['code'] ?? '';
                $status = $result['status'] ?? 0;
                if (in_array($code, ['EVENT_NOT_AVAILABLE', 'SNAPSHOT_EXPIRED', 'INVALID_REQUEST', 'CONTENT_LIMIT_EXCEEDED', 'CONTENT_NOT_READY'], true)
                    && in_array($status, [400, 404, 410, 503], true)) {
                    throw new ServiceProblem($status, $code);
                }
                throw new ServiceProblem(503, 'CONTENT_NOT_READY');
            }
            if (!is_array($result['result']) && !is_string($result['result'])) {
                throw new ServiceProblem(503, 'CONTENT_NOT_READY');
            }
            return $result['result'];
        } finally {
            foreach ([15, 9] as $signal) {
                if (!proc_get_status($process)['running']) {
                    break;
                }
                proc_terminate($process, $signal);
                usleep(20000);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
    }
}
