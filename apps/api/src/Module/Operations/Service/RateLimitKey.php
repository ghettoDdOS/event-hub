<?php

declare(strict_types=1);

namespace App\Module\Operations\Service;

use Symfony\Component\HttpFoundation\Request;

final readonly class RateLimitKey
{
    public function __construct(#[\SensitiveParameter] private string $secret)
    {
        if ('' === $secret) {
            throw new \InvalidArgumentException('An application secret is required to derive rate-limit keys.');
        }
    }

    public function subject(string $profile, #[\SensitiveParameter] string $canonicalSubject): string
    {
        return $this->digest($profile, 'subject', $canonicalSubject);
    }

    public function network(string $profile, Request $request): string
    {
        $ip = $request->getClientIp();
        $packed = null === $ip ? false : inet_pton($ip);
        if (false !== $packed && str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return $this->digest($profile, 'network', false === $packed ? '' : $packed);
    }

    private function digest(string $profile, string $kind, #[\SensitiveParameter] string $value): string
    {
        if (!preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $profile)) {
            throw new \InvalidArgumentException('Invalid rate-limit profile name.');
        }

        return hash_hmac('sha256', "eventhub.rate-limit.v1\0$profile\0$kind\0".$value, $this->secret);
    }
}
