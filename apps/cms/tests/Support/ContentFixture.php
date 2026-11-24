<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class ContentFixture
{
    public static function html(string $text): array
    {
        return [['VALUE' => ['TEXT' => $text, 'TYPE' => 'HTML']]];
    }

    public static function graph(): array
    {
        $blocks = ContentMigrationFixture::blocks();
        $element = new \CIBlockElement();
        $create = static function (string $kind, array $properties) use ($blocks, $element): int {
            $id = (int) $element->Add(['IBLOCK_ID' => $blocks[$kind], 'ACTIVE' => 'N', 'NAME' => 'Same name', 'PROPERTY_VALUES' => ['NAME_EN' => 'Same name'] + $properties]);
            if ($id <= 0) {
                throw new \RuntimeException('Test content creation failed');
            }

            return $id;
        };
        $city = $create('cities', []);
        $topic = $create('topics', []);
        $speaker = $create('speakers', []);
        $venue = $create('venues', ['CITY' => $city, 'ADDRESS_RU' => 'Address', 'ADDRESS_EN' => 'Address', 'TIMEZONE' => 'Europe/Berlin']);
        $values = [
            'NAME_EN' => 'Same name',
            'DESCRIPTION_RU' => self::html('<p>Description RU</p>'),
            'DESCRIPTION_EN' => self::html('<p>Description EN</p>'),
            'PROGRAM_RU' => self::html('<p>Program RU</p>'),
            'PROGRAM_EN' => self::html('<p>Program EN</p>'),
            'VENUE' => $venue, 'SPEAKERS' => [$speaker], 'TOPICS' => [$topic],
            'STARTS_AT_UTC' => '2026-12-20T12:00:00Z',
            'REGISTRATION_OPENS_AT_UTC' => '2026-12-20T11:44:59Z',
            'SEAT_CAPACITY' => '10', 'PRICE_KOPECKS' => '100',
        ];
        $event = $create('events', $values);

        return compact('blocks', 'city', 'topic', 'speaker', 'venue', 'event', 'values');
    }

    public static function value(int $block, int $id, string $code): mixed
    {
        return \CIBlockElement::GetProperty($block, $id, [], ['CODE' => $code])->Fetch()['VALUE'];
    }
}
