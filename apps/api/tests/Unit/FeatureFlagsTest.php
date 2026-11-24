<?php

declare(strict_types=1);

use App\Integration\FeatureFlags\UnleashFlags;
use App\Module\Identity\AccountPrincipal;
use Symfony\Component\HttpClient\MockHttpClient;

it('keeps new features off without a configured or previously resolved source', function (): void {
    $http = new MockHttpClient();
    $flags = new UnleashFlags($http, '', '', '/nonexistent-cache');
    $account = new AccountPrincipal('18d59dc5-870b-43c3-9c49-9c62666306a8', 1, 'Private name', true, ['participant'], true);
    expect($flags->enabled('eventhub.optional-feature', $account))->toBeFalse()
        ->and($http->getRequestsCount())->toBe(0);
});
