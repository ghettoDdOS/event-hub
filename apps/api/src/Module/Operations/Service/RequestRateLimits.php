<?php

declare(strict_types=1);

namespace App\Module\Operations\Service;

use App\Shared\Http\ProblemHttpException;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimit as RateDecision;

final readonly class RequestRateLimits
{
    private const array DEFAULTS = [
        'identity-login-network' => [120, 60],
        'identity-login-address' => [5, 60],
        'identity-registration-network' => [120, 60],
        'identity-registration-address' => [5, 900],
        'identity-resend-network' => [120, 60],
        'identity-resend-address' => [3, 900],
        'identity-recovery-network' => [120, 60],
        'identity-recovery-address' => [3, 900],
        'identity-verify-network' => [120, 60],
        'identity-reset-network' => [120, 60],
        'booking-account' => [12, 60],
        'booking-network' => [5000, 60],
    ];

    /** @var array<string, array{int, int}> */
    private array $profiles;

    public function __construct(
        private RateLimit $limits,
        private RateLimitKey $keys,
        #[Autowire('%env(default:rate_limit.empty:API_RATE_LIMIT_PROFILES)%')] string $configured,
    ) {
        $overrides = json_decode($configured, true, 8, \JSON_THROW_ON_ERROR);
        if (!\is_array($overrides)) {
            throw new \InvalidArgumentException('Invalid API rate limit configuration.');
        }
        $profiles = self::DEFAULTS;
        foreach ($overrides as $profile => $rules) {
            if (!isset($profiles[$profile]) || !\is_array($rules) || 2 !== \count($rules)
                || !\is_int($limit = $rules['limit'] ?? null) || $limit < 1 || $limit > 1_000_000
                || !\is_int($interval = $rules['intervalSeconds'] ?? null) || $interval < 1 || $interval > 86_400) {
                throw new \InvalidArgumentException('Invalid API rate limit profile.');
            }
            $profiles[$profile] = [$limit, $interval];
        }
        $this->profiles = $profiles;
    }

    public function requireNetwork(string $profile, Request $request): void
    {
        $this->require($this->decision($profile, $this->keys->network($profile, $request)));
    }

    public function requireSubject(string $profile, #[\SensitiveParameter] string $subject): void
    {
        $this->require($this->subjectDecision($profile, $subject));
    }

    public function allowSubject(string $profile, #[\SensitiveParameter] string $subject): bool
    {
        return $this->subjectDecision($profile, $subject)->isAccepted();
    }

    private function subjectDecision(string $profile, #[\SensitiveParameter] string $subject): RateDecision
    {
        return $this->decision($profile, $this->keys->subject($profile, $subject));
    }

    private function decision(string $profile, #[\SensitiveParameter] string $key): RateDecision
    {
        [$limit, $seconds] = $this->profiles[$profile] ?? throw new \LogicException('Unknown API rate limit profile.');
        try {
            return $this->limits->consume($profile, $key, $limit, $seconds);
        } catch (DriverException) {
            throw new ProblemHttpException(503, 'RATE_LIMIT_UNAVAILABLE');
        }
    }

    private function require(RateDecision $decision): void
    {
        if (!$decision->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $decision->getRetryAfter()->getTimestamp() - time()));
        }
    }
}
