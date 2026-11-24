<?php

declare(strict_types=1);

namespace App\Module\Notification\Service;

final readonly class ProofKeys
{
    /** @var array<string, string> */
    private array $keys;

    /** @param array<array-key, mixed> $encodedKeys */
    public function __construct(private string $activeKeyId, #[\SensitiveParameter] array $encodedKeys)
    {
        $keys = [];
        foreach ($encodedKeys as $id => $encoded) {
            $key = \is_string($encoded) ? base64_decode($encoded, true) : false;
            if (!\is_string($id) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_.-]{0,127}\z/', $id)
                || false === $key || \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES !== \strlen($key)) {
                throw new \InvalidArgumentException('Invalid notification keyring.');
            }
            $keys[$id] = $key;
        }
        if ('' !== $activeKeyId && !isset($keys[$activeKeyId])) {
            throw new \InvalidArgumentException('Active notification key is not provisioned.');
        }
        $this->keys = $keys;
    }

    /** @return array{ciphertext: string, key_id: string} */
    public function seal(#[\SensitiveParameter] string $link, string $context): array
    {
        $this->requireActive();
        $key = $this->keys[$this->activeKeyId];
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return [
            'ciphertext' => bin2hex($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($link, $context, $nonce, $key)),
            'key_id' => $this->activeKeyId,
        ];
    }

    public function requireActive(): void
    {
        if (!$this->contains($this->activeKeyId)) {
            throw new \LogicException('Active notification key is not provisioned.');
        }
    }

    public function contains(string $keyId): bool
    {
        return isset($this->keys[$keyId]);
    }

    public function open(string $keyId, #[\SensitiveParameter] string $sealed, string $context): string|false
    {
        $nonceBytes = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (\strlen($sealed) < $nonceBytes + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            return false;
        }
        $key = $this->keys[$keyId] ?? throw new \LogicException('Notification delivery key is not provisioned.');

        return sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($sealed, $nonceBytes), $context, substr($sealed, 0, $nonceBytes), $key);
    }
}
