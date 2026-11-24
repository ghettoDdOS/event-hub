<?php

declare(strict_types=1);

use App\Module\Notification\Service\ProofKeys;

it('authenticates the proof delivery context and rejects modified or truncated ciphertext', function (): void {
    $keys = new ProofKeys('active', ['active' => base64_encode(random_bytes(32))]);
    $link = 'https://web.example.test/verify#'.bin2hex(random_bytes(32));
    $seal = $keys->seal($link, 'first recipient and expiry');
    $blob = hex2bin($seal['ciphertext']);
    expect($keys->open($seal['key_id'], $blob, 'first recipient and expiry'))->toBe($link);
    expect($keys->open($seal['key_id'], $blob, 'different recipient or expiry'))->toBeFalse();
    $blob[25] = chr(ord($blob[25]) ^ 1);
    expect($keys->open($seal['key_id'], $blob, 'first recipient and expiry'))->toBeFalse();
    expect($keys->open($seal['key_id'], substr($blob, 0, 16), 'first recipient and expiry'))->toBeFalse();
});
