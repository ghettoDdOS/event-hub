<?php

declare(strict_types=1);

use App\Module\Operations\Service\RateLimitKey;
use Symfony\Component\HttpFoundation\Request;

it('selects the nearest untrusted network address and stores only scoped digests', function (): void {
    expect(class_exists(RateLimitKey::class))->toBeTrue();
    $keys = new RateLimitKey(str_repeat('key-fixture-', 3));
    $previousProxies = Request::getTrustedProxies();
    $previousHeaders = Request::getTrustedHeaderSet();
    Request::setTrustedProxies(['192.0.2.10', '192.0.2.11'], Request::HEADER_X_FORWARDED_FOR);
    $request = static fn (string $peer, string $chain, string $forwarded = ''): Request => Request::create('/fixture', server: [
        'REMOTE_ADDR' => $peer,
        'HTTP_X_FORWARDED_FOR' => $chain,
        'HTTP_FORWARDED' => $forwarded,
    ]);

    try {
        $direct = $keys->network('login', $request('198.51.100.6', ''));
        expect($keys->network('login', $request('198.51.100.6', '203.0.113.24', 'for=203.0.113.42')))->toBe($direct);
        expect($keys->network('login', $request('192.0.2.10', '203.0.113.24, 198.51.100.6, 192.0.2.11')))->toBe($direct);
        expect($keys->network('login', $request('192.0.2.10', '198.51.100.6', 'for=203.0.113.42')))->toBe($direct);
        expect($keys->network('login', $request('::ffff:198.51.100.6', '')))->toBe($direct);
        expect($keys->network('other', $request('198.51.100.6', '')))->not->toBe($direct);
        expect($keys->subject('login', 'fixture@example.test'))->toMatch('/\A[a-f0-9]{64}\z/');
        expect($keys->subject('login', '198.51.100.6'))->not->toBe($direct);
        expect($direct)->toMatch('/\A[a-f0-9]{64}\z/');
    } finally {
        Request::setTrustedProxies($previousProxies, $previousHeaders);
    }
});
