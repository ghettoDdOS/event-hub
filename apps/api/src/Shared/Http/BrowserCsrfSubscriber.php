<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final readonly class BrowserCsrfSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private CsrfTokenManagerInterface $tokens,
        #[Autowire('%env(WEB_ORIGIN)%')]
        private string $webOrigin,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Validate and release the browser session before the firewall checks credentials.
        return [KernelEvents::REQUEST => ['onRequest', 9]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->isMethodSafe()
            || ('POST' === $request->getRealMethod() && 'receiveGatewayNotification' === $request->attributes->get('_route')
                && '/webhooks/gateway' === $request->getPathInfo())) {
            return;
        }
        $token = $request->headers->get('X-CSRF-Token', '');
        if ($request->headers->get('Origin') !== $this->webOrigin || '' === $token
            || !$this->tokens->isTokenValid(new CsrfToken('browser', $token))) {
            throw new AccessDeniedHttpException();
        }
        $request->getSession()->save();
    }
}
