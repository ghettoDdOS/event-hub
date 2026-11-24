<?php

declare(strict_types=1);

namespace App\Integration\FeatureFlags;

use App\Module\Identity\AccountPrincipal;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Unleash\Client\Configuration\UnleashContext;
use Unleash\Client\Unleash;
use Unleash\Client\UnleashBuilder;

final class UnleashFlags
{
    private ?Unleash $sdk = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $url,
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $cacheDirectory,
    ) {
    }

    public function enabled(string $feature, AccountPrincipal $account): bool
    {
        if ('' === $this->url || '' === $this->token || '' === $this->cacheDirectory) {
            return false;
        }

        try {
            $sdk = $this->sdk ??= $this->build();
            // The SDK would otherwise fall back to request identifiers for these fields.
            $context = new UnleashContext(
                currentUserId: $account->id,
                ipAddress: '',
                sessionId: '',
                customContext: ['employee' => $account->toArray()['employee'] ? 'true' : 'false'],
                hostname: '',
            );

            return $sdk->isEnabled($feature, $context);
        } catch (\Throwable) {
            return false;
        }
    }

    private function build(): Unleash
    {
        $url = rtrim($this->url, '/');
        $factory = new Psr17Factory();
        $http = $this->http->withOptions(['max_redirects' => 0, 'timeout' => 0.5, 'max_duration' => 1.0]);
        $cache = new Psr16Cache(new FilesystemAdapter(hash('sha256', $url."\0".$this->token), directory: $this->cacheDirectory));

        return UnleashBuilder::create()
            ->withAppName('eventhub-api')
            ->withAppUrl($url)
            ->withInstanceId('eventhub-api')
            ->withHttpClient(new Psr18Client($http, $factory, $factory))
            ->withRequestFactory($factory)
            ->withHeader('Authorization', $this->token)
            ->withCacheHandler($cache, 15)
            ->withStaleTtl(3600)
            ->withMetricsEnabled(false)
            ->withAutomaticRegistrationEnabled(false)
            ->build();
    }
}
