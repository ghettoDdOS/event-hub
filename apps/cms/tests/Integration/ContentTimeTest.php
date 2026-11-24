<?php

declare(strict_types=1);

use EventHub\Content\Tests\Support\AdminHttp;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

function contentTimeValue(int $block, int $id, string $code): mixed
{
    return CIBlockElement::GetProperty($block, $id, [], ['CODE' => $code])->Fetch()['VALUE'];
}

function contentLocalTime(string $local, string $zone, string $offset = '', string $edit = 'Y'): array
{
    return [['VALUE' => ['LOCAL' => $local, 'TIMEZONE' => $zone, 'OFFSET' => $offset, 'EDIT' => $edit], 'DESCRIPTION' => '']];
}

it('converts native local controls to UTC and does not move saved moments when the venue timezone changes', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $blocks = ContentMigrationFixture::blocks();
        $element = new CIBlockElement();
        $venue = (int) $element->Add(['IBLOCK_ID' => $blocks['venues'], 'NAME' => 'Venue', 'PROPERTY_VALUES' => ['TIMEZONE' => 'Asia/Novosibirsk']]);
        expect($venue)->toBeGreaterThan(0);
        $id = (int) $element->Add(['IBLOCK_ID' => $blocks['events'], 'NAME' => 'Local time', 'ACTIVE' => 'N', 'PROPERTY_VALUES' => [
            'VENUE' => $venue,
            'STARTS_AT_UTC' => contentLocalTime('2026-11-20T19:00', 'Asia/Novosibirsk'),
            'REGISTRATION_OPENS_AT_UTC' => contentLocalTime('2026-11-19T09:00', 'Asia/Novosibirsk'),
        ]]);
        expect($id)->toBeGreaterThan(0)
            ->and(contentTimeValue($blocks['events'], $id, 'STARTS_AT_UTC'))->toBe('2026-11-20T12:00:00Z')
            ->and(contentTimeValue($blocks['events'], $id, 'REGISTRATION_OPENS_AT_UTC'))->toBe('2026-11-19T02:00:00Z');
        CIBlockElement::SetPropertyValuesEx($venue, $blocks['venues'], ['TIMEZONE' => 'Europe/Berlin']);
        expect(contentTimeValue($blocks['events'], $id, 'STARTS_AT_UTC'))->toBe('2026-11-20T12:00:00Z');
        expect($element->Update($id, ['NAME' => 'Unchanged instant', 'PROPERTY_VALUES' => [
            'VENUE' => $venue,
            'STARTS_AT_UTC' => contentLocalTime('2026-11-20T19:00', 'Asia/Novosibirsk', '+07:00', 'N'),
            'REGISTRATION_OPENS_AT_UTC' => contentLocalTime('', '', '', 'N'),
        ]]))->toBeTrue()
            ->and(contentTimeValue($blocks['events'], $id, 'STARTS_AT_UTC'))->toBe('2026-11-20T12:00:00Z')
            ->and(contentTimeValue($blocks['events'], $id, 'REGISTRATION_OPENS_AT_UTC'))->toBe('2026-11-19T02:00:00Z');
        expect($element->Update($id, ['PROPERTY_VALUES' => [
            'VENUE' => $venue,
            'STARTS_AT_UTC' => contentLocalTime('2026-10-25T02:30', 'Europe/Berlin', '+01:00'),
        ]]))->toBeTrue()
            ->and(contentTimeValue($blocks['events'], $id, 'STARTS_AT_UTC'))->toBe('2026-10-25T01:30:00Z');
        expect($element->Update($id, ['PROPERTY_VALUES' => ['VENUE' => $venue]]))->toBeTrue()
            ->and(contentTimeValue($blocks['events'], $id, 'STARTS_AT_UTC'))->toBe('2026-10-25T01:30:00Z');
    });
});

it('rejects invalid local writes before changing main fields or properties', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $blocks = ContentMigrationFixture::blocks();
        $element = new CIBlockElement();
        $venue = (int) $element->Add(['IBLOCK_ID' => $blocks['venues'], 'NAME' => 'Berlin', 'PROPERTY_VALUES' => ['TIMEZONE' => 'Europe/Berlin']]);
        $id = (int) $element->Add(['IBLOCK_ID' => $blocks['events'], 'NAME' => 'Original', 'ACTIVE' => 'N', 'PROPERTY_VALUES' => ['VENUE' => $venue, 'STARTS_AT_UTC' => '2026-11-20T12:00:00Z']]);
        expect($id)->toBeGreaterThan(0);
        foreach ([
            contentLocalTime('2026-10-25T02:30', 'Europe/Berlin'),
            contentLocalTime('2026-03-29T02:30', 'Europe/Berlin', '+01:00'),
            contentLocalTime('2026-11-20T19:00', 'Asia/Novosibirsk'),
            '2026-02-30T12:00:00Z',
            '2026-11-20T12:00:00+00:00',
            [['VALUE' => ['LOCAL' => '2026-11-20T12:00', 'TIMEZONE' => 'Europe/Berlin', 'EDIT' => 'Y', 'EXTRA' => 'ignored']]],
            [['VALUE' => '2026-11-20T12:00:00Z'], ['VALUE' => '2026-11-21T12:00:00Z']],
        ] as $value) {
            expect($element->Update($id, ['NAME' => 'Must not change', 'PROPERTY_VALUES' => ['VENUE' => $venue, 'STARTS_AT_UTC' => $value]]))->toBeFalse()
                ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Original')
                ->and(contentTimeValue($blocks['events'], $id, 'STARTS_AT_UTC'))->toBe('2026-11-20T12:00:00Z');
            $GLOBALS['APPLICATION']->ResetException();
        }
        expect($element->Update($venue, ['NAME' => 'Must not change', 'PROPERTY_VALUES' => ['TIMEZONE' => '+01:00']]))->toBeFalse()
            ->and(contentTimeValue($blocks['venues'], $venue, 'TIMEZONE'))->toBe('Europe/Berlin');
        $GLOBALS['APPLICATION']->ResetException();
    });
});

it('preserves moments on an empty native property set but accepts explicit empty wrappers as clearing a draft moment', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $element = new CIBlockElement();
        $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Empty set', 'ACTIVE' => 'N', 'PROPERTY_VALUES' => [
            'STARTS_AT_UTC' => '2026-11-20T12:00:00Z',
            'REGISTRATION_OPENS_AT_UTC' => '2026-11-19T02:00:00Z',
        ]]);
        expect($id)->toBeGreaterThan(0)
            ->and($element->Update($id, ['NAME' => 'Changed name', 'PROPERTY_VALUES' => []]))->toBeTrue()
            ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Changed name')
            ->and(contentTimeValue($block, $id, 'STARTS_AT_UTC'))->toBe('2026-11-20T12:00:00Z')
            ->and(contentTimeValue($block, $id, 'REGISTRATION_OPENS_AT_UTC'))->toBe('2026-11-19T02:00:00Z');
        foreach ([[], null, ['VALUE' => null], [['VALUE' => '']], contentLocalTime('', 'UTC')] as $empty) {
            expect($element->Update($id, ['PROPERTY_VALUES' => ['STARTS_AT_UTC' => $empty]]))->toBeTrue()
                ->and((string) contentTimeValue($block, $id, 'STARTS_AT_UTC'))->toBe('')
                ->and(contentTimeValue($block, $id, 'REGISTRATION_OPENS_AT_UTC'))->toBe('2026-11-19T02:00:00Z');
            CIBlockElement::SetPropertyValuesEx($id, $block, ['STARTS_AT_UTC' => '2026-11-20T12:00:00Z']);
        }
    });
});

it('validates UTC and IANA timezone on direct native setters including native alias selectors', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $blocks = ContentMigrationFixture::blocks();
        $element = new CIBlockElement();
        foreach ([
            ['events', 'STARTS_AT_UTC', '2026-11-20T12:00:00Z', '2026-11-20T19:00'],
            ['events', 'REGISTRATION_OPENS_AT_UTC', '2026-11-19T12:00:00Z', '2026-02-30T12:00:00Z'],
            ['venues', 'TIMEZONE', 'Europe/Berlin', 'MSK'],
        ] as [$kind, $code, $valid, $invalid]) {
            $block = $blocks[$kind];
            $props = ContentMigrationFixture::properties($block);
            $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Direct', 'ACTIVE' => 'N', 'PROPERTY_VALUES' => [$code => $valid]]);
            expect($id)->toBeGreaterThan(0);
            foreach ([$code, strtolower($code), '00' . $props[$code]['ID'], $props[$code]['ID'] . 'suffix'] as $selector) {
                expect(fn() => CIBlockElement::SetPropertyValues($id, $block, $invalid, $selector))->toThrow(DomainException::class)
                    ->and(contentTimeValue($block, $id, $code))->toBe($valid);
                CIBlockElement::SetPropertyValues($id, $block, $valid, $selector);
                expect(contentTimeValue($block, $id, $code))->toBe($valid);
            }
            expect(fn() => CIBlockElement::SetPropertyValuesEx($id, $block, [$code => $invalid]))->toThrow(DomainException::class)
                ->and(contentTimeValue($block, $id, $code))->toBe($valid);
            CIBlockElement::SetPropertyValuesEx($id, $block, [$code => $valid]);
            expect(contentTimeValue($block, $id, $code))->toBe($valid);
            if ($kind === 'events') {
                expect(fn() => CIBlockElement::SetPropertyValuesEx($id, $block, [$code => contentLocalTime('2026-11-20T12:00', 'UTC', '', 'N')]))->toThrow(DomainException::class)
                    ->and(contentTimeValue($block, $id, $code))->toBe($valid);
            }
        }
    });
});

it('shows localized native time controls without requiring the XML_ID option and saves a real form POST', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $blocks = ContentMigrationFixture::blocks();
        $props = ContentMigrationFixture::properties($blocks['events']);
        $element = new CIBlockElement();
        $venue = (int) $element->Add(['IBLOCK_ID' => $blocks['venues'], 'NAME' => 'Berlin', 'PROPERTY_VALUES' => ['TIMEZONE' => 'Europe/Berlin']]);
        $id = (int) $element->Add(['IBLOCK_ID' => $blocks['events'], 'NAME' => 'Native event', 'ACTIVE' => 'N', 'PROPERTY_VALUES' => ['VENUE' => $venue, 'STARTS_AT_UTC' => '2026-10-25T01:30:00Z']]);
        expect($id)->toBeGreaterThan(0);
        $http = new AdminHttp();
        $http->login(getenv('CMS_ADMIN_LOGIN'), getenv('CMS_ADMIN_PASSWORD'));
        foreach (['ru', 'en'] as $language) {
            $url = "/bitrix/admin/iblock_element_edit.php?IBLOCK_ID={$blocks['events']}&type=eventhub&ID=$id&lang=$language";
            $page = $http->request($url);
            $prefix = "PROP[{$props['STARTS_AT_UTC']['ID']}][n0][VALUE]";
            expect(AdminHttp::input($page, $prefix . '[LOCAL]'))->toBe('2026-10-25T02:30:00')
                ->and(AdminHttp::input($page, $prefix . '[TIMEZONE]'))->toBe('Europe/Berlin')
                ->and(AdminHttp::input($page, $prefix . '[OFFSET]'))->toBe('+01:00');
            $rejected = $http->request($url, [
                'Update' => 'Y', 'apply' => 'Y', 'sessid' => AdminHttp::csrf($page),
                'NAME' => 'Must not change', 'ACTIVE' => 'N',
                'PROP' => [
                    $props['VENUE']['ID'] => [['VALUE' => $venue]],
                    $props['STARTS_AT_UTC']['ID'] => contentLocalTime('2026-10-25T02:30', 'Europe/Berlin'),
                ],
            ]);
            expect(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Native event')
                ->and(contentTimeValue($blocks['events'], $id, 'STARTS_AT_UTC'))->toBe('2026-10-25T01:30:00Z')
                ->and(AdminHttp::input($rejected, $prefix . '[LOCAL]'))->toBe('2026-10-25T02:30')
                ->and(str_contains($rejected, $language === 'ru' ? 'Некорректное время' : 'Invalid event time'))->toBeTrue();
            $http->request($url, [
                'Update' => 'Y', 'apply' => 'Y', 'sessid' => AdminHttp::csrf($page),
                'NAME' => 'Native event', 'ACTIVE' => 'N',
                'PROP' => [
                    $props['VENUE']['ID'] => [['VALUE' => $venue]],
                    $props['STARTS_AT_UTC']['ID'] => contentLocalTime('2026-10-25T02:30', 'Europe/Berlin', '+02:00'),
                ],
            ]);
            expect(contentTimeValue($blocks['events'], $id, 'STARTS_AT_UTC'))->toBe('2026-10-25T00:30:00Z');
            CIBlockElement::SetPropertyValuesEx($id, $blocks['events'], ['STARTS_AT_UTC' => '2026-10-25T01:30:00Z']);
        }
    });
});
