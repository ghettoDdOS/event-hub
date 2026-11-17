<?php

declare(strict_types=1);

use Symfony\Contracts\HttpClient\HttpClientInterface;

it('provides scoped external clients from environment configuration', function (): void {
    self::bootKernel();
    foreach (['cms.client', 'gateway.client', 'partner.client'] as $id) {
        expect(self::getContainer()->get('test.'.$id))->toBeInstanceOf(HttpClientInterface::class);
    }
});

it('rejects a missing required external origin when resolving its client', function (): void {
    $previous = $_SERVER['CMS_API_URL'];
    unset($_SERVER['CMS_API_URL'], $_ENV['CMS_API_URL']);
    putenv('CMS_API_URL');
    try {
        self::bootKernel();
        expect(fn () => self::getContainer()->get('test.cms.client'))
            ->toThrow(Symfony\Component\DependencyInjection\Exception\EnvNotFoundException::class, 'CMS_API_URL');
    } finally {
        $_SERVER['CMS_API_URL'] = $_ENV['CMS_API_URL'] = $previous;
    }
});
