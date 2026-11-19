<?php

declare(strict_types=1);

use App\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

it('keeps test routes out of the production kernel', function (): void {
    $kernel = new Kernel('prod', false);
    $kernel->boot();
    try {
        $router = $kernel->getContainer()->get('router');
        expect($router)->toBeInstanceOf(RouterInterface::class);
        expect(array_keys($router->getRouteCollection()->all()))->toContain('getLiveness', 'getReadiness', 'getCsrfContext');
        foreach ($router->getRouteCollection() as $route) {
            expect($route->getPath())->not->toStartWith('/_test');
        }
        foreach (['/_test/session', '/_test/error', '/_test/validation'] as $path) {
            $response = $kernel->handle(Request::create($path));
            expect($response->getStatusCode())->toBe(404);
            expect($response->headers->get('Content-Type'))->toStartWith('application/problem+json');
        }
    } finally {
        $kernel->shutdown();
    }
});
