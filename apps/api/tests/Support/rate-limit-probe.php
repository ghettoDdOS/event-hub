<?php

declare(strict_types=1);

use App\Kernel;
use App\Module\Operations\Service\RateLimit;
use App\Module\Operations\Service\RateLimitKey;

require dirname(__DIR__).'/bootstrap.php';

$mode = $argv[1] ?? '';
$runId = $argv[2] ?? '';
if ('1' !== getenv('API_TEST_INFRASTRUCTURE') || !in_array($mode, ['consume', 'cleanup'], true) || !preg_match('/\A[a-z0-9-]{1,32}\z/', $runId)) {
    throw new InvalidArgumentException('Usage on an isolated test runtime: rate-limit-probe.php consume|cleanup RUN_ID');
}

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer();
$key = $container->get(RateLimitKey::class)->subject('replica', $runId.'@example.test');
if ('consume' === $mode) {
    $decision = $container->get(RateLimit::class)->consume('replica', $key, 1, 60);
    fwrite(STDOUT, $decision->isAccepted() ? "accepted\n" : "limited\n");
} else {
    $container->get('doctrine.dbal.default_connection')->executeStatement('DELETE FROM public.api_rate_limit WHERE bucket_key = ?', ['replica-'.$key]);
}
