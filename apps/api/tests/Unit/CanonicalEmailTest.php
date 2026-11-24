<?php

declare(strict_types=1);

use App\Module\Identity\CanonicalEmail;

it('preserves the UTF-8 delivery local part and shares a canonical key across equivalent inputs', function (): void {
    expect(class_exists(CanonicalEmail::class))->toBeTrue();

    $address = CanonicalEmail::fromInput(" \tИмя.Тест+Событие@ДОМЕН.РФ \t");
    expect($address->deliveryAddress)->toBe('Имя.Тест+Событие@xn--d1acufc.xn--p1ai')
        ->and($address->comparisonKey)->toBe('имя.тест+событие@xn--d1acufc.xn--p1ai')
        ->and(CanonicalEmail::fromInput('имя.тест+событие@xn--d1acufc.xn--p1ai')->comparisonKey)->toBe($address->comparisonKey)
        ->and(CanonicalEmail::fromInput('имятест+событие@домен.рф')->comparisonKey)->not->toBe($address->comparisonKey)
        ->and(CanonicalEmail::fromInput('имя.тест@домен.рф')->comparisonKey)->not->toBe($address->comparisonKey);
});

it('uses NFC and full Unicode folding only for the local comparison key and nontransitional IDNA for the domain', function (): void {
    expect(class_exists(CanonicalEmail::class))->toBeTrue();

    $local = "Straße.E\u{0301}";
    $address = CanonicalEmail::fromInput($local.'@teßt.com');
    expect($address->deliveryAddress)->toBe($local.'@xn--tet-6ka.com')
        ->and($address->comparisonKey)->toBe('strasse.é@xn--tet-6ka.com')
        ->and(CanonicalEmail::fromInput('STRASSE.É@xn--tet-6ka.com')->comparisonKey)->toBe($address->comparisonKey)
        ->and(CanonicalEmail::fromInput('STRASSE.É@tesst.com')->comparisonKey)->not->toBe($address->comparisonKey);
});

it('checks SMTP octets independently of the number of Unicode code points', function (): void {
    expect(class_exists(CanonicalEmail::class))->toBeTrue();

    $domain = str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 62);
    $local = str_repeat('🔑', 16);
    expect(CanonicalEmail::fromInput($local.'@example.test')->deliveryAddress)->toBe($local.'@example.test')
        ->and(CanonicalEmail::fromInput(str_repeat('a', 63).'@'.$domain)->deliveryAddress)->toHaveLength(254)
        ->and(fn () => CanonicalEmail::fromInput($local.'a@example.test'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CanonicalEmail::fromInput(str_repeat('a', 64).'@'.$domain))->toThrow(InvalidArgumentException::class);
});

it('rejects invalid or ambiguous mailbox input rather than transforming it', function (string $email): void {
    expect(class_exists(CanonicalEmail::class))->toBeTrue();
    expect(fn () => CanonicalEmail::fromInput($email))->toThrow(InvalidArgumentException::class);
})->with([
    '"a"@example.test',
    'Name <a@example.test>',
    'a..b@example.test',
    '.a@example.test',
    'a.@example.test',
    "a\u{0085}b@example.test",
    "a\u{00A0}b@example.test",
    "a\u{FEFF}@example.test",
    "a@example.test\n",
    'a@@example.test',
    'a@example',
    'a@example.test.',
    'a@example..test',
    'a@bad_label.test',
    'a@127.0.0.1',
    "a@a\u{200D}b.test",
    'a@אa.test',
    'a@'.str_repeat('b', 64).'.test',
    str_repeat(' ', 500).'a@example.test',
    "a\xFF@example.test",
]);
