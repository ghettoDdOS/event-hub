<?php

declare(strict_types=1);

namespace App\Module\Notification\DTO;

final readonly class Notification
{
    public function __construct(
        public string $cause,
        public string $recipient,
        public string $kind,
        public string $locale,
        public int $templateVersion,
        public string $subject,
        public string $body,
        #[\SensitiveParameter] public ?ProofLink $proof = null,
    ) {
        if ('' === $cause || \strlen($cause) > 255 || !preg_match('/\A[a-z][a-z0-9_.-]{0,127}\z/', $kind)
            || \strlen($recipient) > 254 || !\in_array($locale, ['ru', 'en'], true)
            || $templateVersion < 1 || $templateVersion > 2_147_483_647
            || '' === $subject || \strlen($subject) > 512 || preg_match('/[\r\n]/', $subject)
            || '' === $body || \strlen($body) > 16_384
            || (null !== $proof && (str_contains($subject, $proof->url) || str_contains($body, $proof->url)))) {
            throw new \InvalidArgumentException('Invalid notification.');
        }
    }
}
