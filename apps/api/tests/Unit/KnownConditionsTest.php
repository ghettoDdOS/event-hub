<?php

declare(strict_types=1);

use App\Module\Content\KnownConditions;

it('uses known publication and the paid or free registration boundary', function (string $status, int $price, string $at, bool $expected): void {
    $conditions = new KnownConditions('id', 1, $status, new DateTimeImmutable('2030-01-01T12:00:00Z'),
        new DateTimeImmutable('2030-01-01T10:00:00Z'), 25, $price);
    expect($conditions->registrationIsOpen(new DateTimeImmutable($at)))->toBe($expected);
})->with([
    ['published', 100, '2030-01-01T09:59:59Z', false],
    ['published', 100, '2030-01-01T10:00:00Z', true],
    ['published', 100, '2030-01-01T11:44:59Z', true],
    ['published', 100, '2030-01-01T11:45:00Z', false],
    ['published', 0, '2030-01-01T11:59:59Z', true],
    ['published', 0, '2030-01-01T12:00:00Z', false],
    ['hidden', 0, '2030-01-01T11:00:00Z', false],
    ['archived', 0, '2030-01-01T11:00:00Z', false],
]);
