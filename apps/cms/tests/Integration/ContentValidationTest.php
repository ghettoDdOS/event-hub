<?php

declare(strict_types=1);

use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\AdminHttp;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('allows incomplete drafts but rejects incomplete publication before changing fields or properties', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $fixture = ContentFixture::graph();
        $block = $fixture['blocks']['events'];
        $element = new CIBlockElement();
        $draft = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Draft', 'ACTIVE' => 'N']);
        expect($draft)->toBeGreaterThan(0)
            ->and($element->Update($draft, ['ACTIVE' => 'Y', 'NAME' => 'Must not change']))->toBeFalse()
            ->and(CIBlockElement::GetByID($draft)->Fetch()['NAME'])->toBe('Draft')
            ->and(CIBlockElement::GetByID($draft)->Fetch()['ACTIVE'])->toBe('N');
        $GLOBALS['APPLICATION']->ResetException();
        expect($element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Invalid publication', 'ACTIVE' => 'Y']))->toBeFalse();
        $GLOBALS['APPLICATION']->ResetException();
        expect($element->Update($fixture['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        foreach ([
            ['~NAME' => "'raw changed'"], ['active' => 'N'],
            ['ACTIVE_FROM' => '01.01.2027 12:00:00'], ['ACTIVE_TO' => '01.01.2027 12:00:00'],
        ] as $fields) {
            expect($element->Update($fixture['event'], $fields))->toBeFalse()
                ->and(CIBlockElement::GetByID($fixture['event'])->Fetch()['NAME'])->toBe('Same name');
            $GLOBALS['APPLICATION']->ResetException();
        }
        foreach ([
            ['NAME_EN', ''], ['PROGRAM_EN', ContentFixture::html('<p>&nbsp; </p>')],
            ['DESCRIPTION_RU', ContentFixture::html('<p><br></p>')],
            ['VENUE', $fixture['speaker']], ['SPEAKERS', [$fixture['city']]], ['TOPICS', [999999999]],
            ['SEAT_CAPACITY', '0'], ['SEAT_CAPACITY', '1.5'], ['SEAT_CAPACITY', '2147483648'],
            ['PRICE_KOPECKS', '-1'], ['PRICE_KOPECKS', '1e3'], ['PRICE_KOPECKS', '9007199254740992'],
            ['ORGANIZERS', ['opaque id']], ['ORGANIZERS', ["opaque\tid"]],
            ['REGISTRATION_OPENS_AT_UTC', '2026-12-20T11:45:00Z'],
        ] as [$code, $value]) {
            expect($element->Update($fixture['event'], ['NAME' => 'Must not change', 'PROPERTY_VALUES' => array_replace($fixture['values'], [$code => $value])]))->toBeFalse()
                ->and(CIBlockElement::GetByID($fixture['event'])->Fetch()['NAME'])->toBe('Same name')
                ->and(ContentFixture::value($block, $fixture['event'], 'SEAT_CAPACITY'))->toBe('10');
            $GLOBALS['APPLICATION']->ResetException();
        }
        expect($element->Update($fixture['event'], ['PROPERTY_VALUES' => array_replace($fixture['values'], [
            'SPEAKERS' => [], 'TOPICS' => [], 'PRICE_KOPECKS' => '0',
            'REGISTRATION_OPENS_AT_UTC' => '2026-12-20T11:59:59Z',
        ])]))->toBeTrue();
        expect($element->Update($fixture['event'], ['PROPERTY_VALUES' => array_replace($fixture['values'], [
            'PRICE_KOPECKS' => '0', 'REGISTRATION_OPENS_AT_UTC' => '2026-12-20T12:00:00Z',
        ])]))->toBeFalse();
        $GLOBALS['APPLICATION']->ResetException();
    });
});

it('validates every native property write using its effective replacement or patch semantics', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $fixture = ContentFixture::graph();
        $block = $fixture['blocks']['events'];
        $id = $fixture['event'];
        $props = ContentMigrationFixture::properties($block);
        expect((new CIBlockElement())->Update($id, ['ACTIVE' => 'Y']))->toBeTrue();
        foreach (['SEAT_CAPACITY', strtolower('SEAT_CAPACITY'), '00' . $props['SEAT_CAPACITY']['ID'], $props['SEAT_CAPACITY']['ID'] . 'suffix'] as $selector) {
            expect(fn() => CIBlockElement::SetPropertyValues($id, $block, '0', $selector))->toThrow(DomainException::class)
                ->and(ContentFixture::value($block, $id, 'SEAT_CAPACITY'))->toBe('10');
            CIBlockElement::SetPropertyValues($id, $block, '11', $selector);
            expect(ContentFixture::value($block, $id, 'SEAT_CAPACITY'))->toBe('11');
            CIBlockElement::SetPropertyValuesEx($id, $block, ['SEAT_CAPACITY' => '10']);
        }
        expect(fn() => CIBlockElement::SetPropertyValuesEx($id, $block, ['NAME_EN' => '', 'SEAT_CAPACITY' => '12']))->toThrow(DomainException::class)
            ->and(ContentFixture::value($block, $id, 'SEAT_CAPACITY'))->toBe('10');
        expect(fn() => CIBlockElement::SetPropertyValues($id, $block, ['SEAT_CAPACITY' => '12']))->toThrow(DomainException::class)
            ->and(ContentFixture::value($block, $id, 'NAME_EN'))->toBe('Same name');
        expect(fn() => CIBlockElement::SetPropertyValuesEx($id, $block, ['SEAT_CAPACITY' => '12', (int) $props['SEAT_CAPACITY']['ID'] => '0']))->toThrow(DomainException::class);
        expect(fn() => CIBlockElement::SetPropertyValuesEx($id, $block, ['ORGANIZERS' => ['opaque id']]))->toThrow(DomainException::class);
        CIBlockElement::SetPropertyValues($id, $block, array_replace($fixture['values'], ['SEAT_CAPACITY' => '2147483647', 'PRICE_KOPECKS' => '9007199254740991']));
        expect(ContentFixture::value($block, $id, 'SEAT_CAPACITY'))->toBe('2147483647')
            ->and(ContentFixture::value($block, $id, 'PRICE_KOPECKS'))->toBe('9007199254740991');
        $element = new CIBlockElement();
        $max = (int) $element->Add(['IBLOCK_ID' => $block, 'ACTIVE' => 'Y', 'NAME' => 'Published maximum', 'PROPERTY_VALUES' => array_replace($fixture['values'], ['PRICE_KOPECKS' => '9007199254740991'])]);
        expect($max)->toBeGreaterThan(0)
            ->and(ContentFixture::value($block, $max, 'PRICE_KOPECKS'))->toBe('9007199254740991');
    });
});

it('returns localized publication errors in real native RU and EN form posts without partially publishing', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $fixture = ContentFixture::graph();
        $block = $fixture['blocks']['events'];
        $id = $fixture['event'];
        $props = ContentMigrationFixture::properties($block);
        $http = new AdminHttp();
        $http->login(getenv('CMS_ADMIN_LOGIN'), getenv('CMS_ADMIN_PASSWORD'));
        foreach (['ru', 'en'] as $language) {
            $url = "/bitrix/admin/iblock_element_edit.php?IBLOCK_ID=$block&type=eventhub&ID=$id&lang=$language";
            $page = $http->request($url);
            $result = $http->request($url, [
                'Update' => 'Y', 'apply' => 'Y', 'sessid' => AdminHttp::csrf($page),
                'NAME' => 'Must not publish', 'ACTIVE' => 'Y',
                'PROP' => [$props['NAME_EN']['ID'] => [['VALUE' => '']]],
            ]);
            expect(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Same name')
                ->and(CIBlockElement::GetByID($id)->Fetch()['ACTIVE'])->toBe('N')
                ->and(ContentFixture::value($block, $id, 'NAME_EN'))->toBe('Same name')
                ->and(str_contains($result, $language === 'ru' ? 'Невозможно сохранить' : 'Cannot save a published'))->toBeTrue()
                ->and(str_contains($result, 'NAME_EN'))->toBeTrue();
        }
    });
});

it('preserves complete referenced dictionaries including indirect cities when an active event uses them', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $fixture = ContentFixture::graph();
        $element = new CIBlockElement();
        expect($element->Update($fixture['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        foreach (['city' => 'cities', 'topic' => 'topics', 'speaker' => 'speakers', 'venue' => 'venues'] as $key => $kind) {
            expect($element->Update($fixture[$key], ['NAME' => 'Must not change', 'PROPERTY_VALUES' => ['NAME_EN' => '']]))->toBeFalse()
                ->and(CIBlockElement::GetByID($fixture[$key])->Fetch()['NAME'])->toBe('Same name');
            $GLOBALS['APPLICATION']->ResetException();
            expect(fn() => CIBlockElement::SetPropertyValuesEx($fixture[$key], $fixture['blocks'][$kind], ['NAME_EN' => '']))->toThrow(DomainException::class)
                ->and(ContentFixture::value($fixture['blocks'][$kind], $fixture[$key], 'NAME_EN'))->toBe('Same name');
        }
        expect(fn() => CIBlockElement::SetPropertyValuesEx($fixture['speaker'], $fixture['blocks']['speakers'], [
            'BIO_RU' => ContentFixture::html('<p>RU only</p>'),
        ]))->toThrow(DomainException::class);
        CIBlockElement::SetPropertyValuesEx($fixture['speaker'], $fixture['blocks']['speakers'], [
            'BIO_RU' => ContentFixture::html('<p>Same biography</p>'), 'BIO_EN' => ContentFixture::html('<p>Same biography</p>'),
            'POSITION_RU' => 'Same position', 'POSITION_EN' => 'Same position',
        ]);
        expect(ContentFixture::value($fixture['blocks']['speakers'], $fixture['speaker'], 'BIO_EN')['TEXT'])->toBe('<p>Same biography</p>');
    });
});

it('requires translated cover alternatives only while the prospective event still has an image', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $path = tempnam('/tmp', 'eh-cover-');
        $image = imagecreatetruecolor(2, 2);
        imagepng($image, $path);
        $upload = ['name' => 'cover.png', 'tmp_name' => $path, 'size' => filesize($path), 'type' => 'image/png'];
        $element = new CIBlockElement();
        try {
            expect($element->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue()
                ->and($element->Update($f['event'], ['DETAIL_PICTURE' => $upload]))->toBeFalse();
            $GLOBALS['APPLICATION']->ResetException();
            expect($element->Update($f['event'], ['DETAIL_PICTURE' => $upload, 'PROPERTY_VALUES' => $f['values'] + ['COVER_ALT_RU' => 'Обложка', 'COVER_ALT_EN' => 'Cover']]))->toBeTrue();
            expect($element->Update($f['event'], ['DETAIL_PICTURE' => ['del' => 'Y'], 'PROPERTY_VALUES' => $f['values']]))->toBeTrue()
                ->and((int) CIBlockElement::GetByID($f['event'])->Fetch()['DETAIL_PICTURE'])->toBe(0)
                ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'COVER_ALT_EN'))->toBeNull();
        } finally {
            unlink($path);
        }
    });
});
