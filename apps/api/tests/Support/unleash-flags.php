<?php

declare(strict_types=1);

use App\Integration\FeatureFlags\UnleashFlags;
use App\Module\Identity\AccountPrincipal;
use Symfony\Component\HttpClient\HttpClient;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$selected = new AccountPrincipal('402cb0eb-ec24-46e5-8014-a796b580da9d', 1, 'Selected fixture', true, ['participant'], false);
$employee = new AccountPrincipal('91977686-7969-493c-8475-3f274cd40724', 1, 'Employee fixture', true, ['participant'], true);
$plain = new AccountPrincipal('bb8df7d8-e829-498b-ae8d-499114d3ac4f', 1, 'Plain fixture', true, ['participant'], false);
$mode = $argv[1] ?? '';
$url = (string) getenv('UNLEASH_API_URL');
$http = HttpClient::create(['max_redirects' => 0, 'timeout' => 2, 'max_duration' => 4]);

try {
    if (\in_array($mode, ['configure', 'disable', 'enable'], true)) {
        $post = static function (string $path, ?array $payload = null) use ($http, $url): void {
            $options = ['headers' => ['Authorization' => (string) getenv('UNLEASH_TEST_ADMIN_TOKEN')]];
            if (null !== $payload) {
                $options['json'] = $payload;
            }
            $status = $http->request('POST', $url.'/admin/'.$path, $options)->getStatusCode();
            if ($status < 200 || $status >= 300) {
                fwrite(STDERR, sprintf("Unleash test setup failed for %s (HTTP %d).\n", $path, $status));
                throw new RuntimeException('Unleash test setup failed.');
            }
        };
        $features = 'projects/default/features';
        if ('configure' !== $mode) {
            $state = 'enable' === $mode ? 'on' : 'off';
            $post("$features/eventhub.probe.all/environments/development/$state");
        } else {
            $post('context', ['name' => 'employee', 'description' => 'Explicit EventHub employee cohort']);
            $rollout = ['name' => 'flexibleRollout', 'parameters' => ['rollout' => '100', 'stickiness' => 'userId', 'groupId' => 'eventhub-probe']];
            foreach ([
                'selected' => ['contextName' => 'userId', 'operator' => 'IN', 'values' => [$selected->id]],
                'employee' => ['contextName' => 'employee', 'operator' => 'IN', 'values' => ['true']],
                'all' => null,
                'off' => null,
            ] as $key => $constraint) {
                $feature = 'eventhub.probe.'.$key;
                $post($features, ['name' => $feature, 'type' => 'release']);
                $environment = "$features/$feature/environments/development";
                $post("$environment/strategies", $rollout + ['constraints' => null === $constraint ? [] : [$constraint]]);
                if ('off' !== $key) {
                    $post("$environment/on");
                }
            }
        }
    } elseif (\in_array($mode, ['online', 'offline'], true)) {
        $cache = (string) getenv('UNLEASH_CACHE_DIR');
        $token = (string) getenv('UNLEASH_API_TOKEN');
        $flags = new UnleashFlags($http, $url, $token, "$cache/warm");
        foreach ([
            ['selected', $selected, true], ['selected', $employee, false], ['selected', $plain, false],
            ['employee', $selected, false], ['employee', $employee, true], ['employee', $plain, false],
            ['all', $plain, true], ['off', $employee, false], ['unknown', $selected, false],
        ] as [$name, $account, $expected]) {
            if ($flags->enabled('eventhub.probe.'.$name, $account) !== $expected || ['ROLE_PARTICIPANT'] !== $account->getRoles()) {
                throw new RuntimeException('Unexpected cohort decision.');
            }
        }
        if ('offline' === $mode && (new UnleashFlags($http, $url, $token, "$cache/cold"))->enabled('eventhub.probe.all', $selected)) {
            throw new RuntimeException('Cold cache should not enable a feature.');
        }
    } else {
        throw new RuntimeException('Unknown probe mode.');
    }
    echo "PASS Unleash $mode.\n";
} catch (Throwable) {
    fwrite(STDERR, "Unleash probe failed ($mode).\n");
    exit(1);
}
