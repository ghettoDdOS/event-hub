<?php

declare(strict_types=1);

use Bitrix\Main\EventManager;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('creates five linked bilingual content blocks and restricted empty groups without replacing edits on repeat', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $blocks = ContentMigrationFixture::blocks();
        expect(array_keys($blocks))->toBe(['cities', 'events', 'speakers', 'topics', 'venues'])
            ->and($manager->getVersionTable()->getRecords())->toHaveCount(1);
        $expected = [
            'cities' => ['NAME_EN'],
            'topics' => ['NAME_EN'],
            'venues' => ['ADDRESS_EN', 'ADDRESS_RU', 'CITY', 'NAME_EN', 'TIMEZONE'],
            'speakers' => ['BIO_EN', 'BIO_RU', 'NAME_EN', 'POSITION_EN', 'POSITION_RU'],
            'events' => ['ARCHIVED', 'COVER_ALT_EN', 'COVER_ALT_RU', 'DESCRIPTION_EN', 'DESCRIPTION_RU', 'NAME_EN', 'ORGANIZERS', 'PRICE_KOPECKS', 'PROGRAM_EN', 'PROGRAM_RU', 'REGISTRATION_OPENS_AT_UTC', 'SEAT_CAPACITY', 'SPEAKERS', 'STARTS_AT_UTC', 'TOPICS', 'VENUE'],
        ];
        $marketerId = (int) CGroup::GetIDByCode('eventhub_content_marketer');
        $organizerId = (int) CGroup::GetIDByCode('eventhub_content_organizer');
        expect($marketerId)->toBeGreaterThan(2)
            ->and($organizerId)->toBeGreaterThan(2);
        foreach ([$marketerId, $organizerId] as $groupId) {
            expect(CGroup::GetGroupUser($groupId))->toBe([])
                ->and(CGroup::GetByID($groupId)->Fetch()['ANONYMOUS'])->toBe('N');
        }
        foreach ($expected as $code => $propertyCodes) {
            $blockId = $blocks[$code];
            $row = CIBlock::GetByID($blockId)->Fetch();
            expect($row['RIGHTS_MODE'])->toBe('S')
                ->and((int) $row['VERSION'])->toBe(2)
                ->and($row['INDEX_ELEMENT'])->toBe('N')
                ->and($row['INDEX_SECTION'])->toBe('N');
            $permissions = CIBlock::GetGroupPermissions($blockId);
            expect($permissions[2] ?? 'D')->toBe('D')
                ->and($permissions[$marketerId] ?? 'D')->toBe('W')
                ->and($permissions[$organizerId] ?? 'D')->toBe('D')
                ->and($permissions[1] ?? 'D')->toBe('X')
                ->and($permissions)->toHaveCount(2);
            expect(array_keys(ContentMigrationFixture::properties($blockId)))->toBe($propertyCodes);
        }
        $events = ContentMigrationFixture::properties($blocks['events']);
        $venues = ContentMigrationFixture::properties($blocks['venues']);
        foreach (['VENUE' => 'venues', 'SPEAKERS' => 'speakers', 'TOPICS' => 'topics'] as $property => $target) {
            expect($events[$property]['PROPERTY_TYPE'])->toBe('E')
                ->and((int) $events[$property]['LINK_IBLOCK_ID'])->toBe($blocks[$target]);
        }
        expect($venues['CITY']['PROPERTY_TYPE'])->toBe('E')
            ->and((int) $venues['CITY']['LINK_IBLOCK_ID'])->toBe($blocks['cities'])
            ->and($events['SPEAKERS']['MULTIPLE'])->toBe('Y')
            ->and($events['TOPICS']['MULTIPLE'])->toBe('Y')
            ->and($events['ORGANIZERS']['PROPERTY_TYPE'])->toBe('S')
            ->and($events['ORGANIZERS']['MULTIPLE'])->toBe('Y')
            ->and($events['VENUE']['MULTIPLE'])->toBe('N');
        foreach (['DESCRIPTION_RU', 'DESCRIPTION_EN', 'PROGRAM_RU', 'PROGRAM_EN'] as $property) {
            expect($events[$property]['USER_TYPE'])->toBe('HTML')
                ->and($events[$property]['IS_REQUIRED'])->toBe('N');
        }
        foreach (['BIO_RU', 'BIO_EN'] as $property) {
            expect(ContentMigrationFixture::properties($blocks['speakers'])[$property]['USER_TYPE'])->toBe('HTML');
        }
        expect($events['PRICE_KOPECKS']['PROPERTY_TYPE'])->toBe('N')
            ->and($events['SEAT_CAPACITY']['PROPERTY_TYPE'])->toBe('N')
            ->and(CIBlock::GetFields($blocks['events'])['ACTIVE']['DEFAULT_VALUE'])->toBe('N')
            ->and(CIBlock::GetFields($blocks['events'])['XML_ID']['IS_REQUIRED'])->toBe('Y');
        $element = new CIBlockElement();
        $id = (int) $element->Add([
            'IBLOCK_ID' => $blocks['cities'],
            'XML_ID' => 'fb9b41dc-53fe-44f0-b207-93a25793ad73',
            'NAME' => 'Edited city',
            'PROPERTY_VALUES' => ['NAME_EN' => 'Edited English city'],
        ]);
        expect($id)->toBeGreaterThan(0);
        $propertyId = (int) ContentMigrationFixture::properties($blocks['cities'])['NAME_EN']['ID'];
        expect((new CIBlockProperty())->Update($propertyId, ['NAME' => 'Edited label']))->toBeTrue();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeFalse()
            ->and($manager->getVersionTable()->getRecords())->toHaveCount(1);
        $migration = new Sprint\Migration\ContentStructure20261120000001();
        $migration->up();
        expect(ContentMigrationFixture::blocks())->toBe($blocks)
            ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Edited city')
            ->and(CIBlockElement::GetProperty($blocks['cities'], $id, [], ['CODE' => 'NAME_EN'])->Fetch()['VALUE'])->toBe('Edited English city')
            ->and(ContentMigrationFixture::properties($blocks['cities'])['NAME_EN']['NAME'])->toBe('Edited label');
        expect(static fn() => $migration->down())->toThrow(RuntimeException::class)
            ->and(ContentMigrationFixture::blocks())->toBe($blocks);
    });
});

it('upgrades numeric prices without changing property identity or editor values and roundtrips the maximum integer without float conversion', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $property = ContentMigrationFixture::properties($block)['PRICE_KOPECKS'];
        $element = new CIBlockElement();
        $ids = [];
        foreach (['0', '100', '12345678901234'] as $price) {
            $id = (int) $element->Add(['IBLOCK_ID' => $block, 'ACTIVE' => 'N', 'NAME' => 'Retained editor name', 'PROPERTY_VALUES' => ['PRICE_KOPECKS' => $price, 'NAME_EN' => 'Retained translation']]);
            expect($id)->toBeGreaterThan(0);
            $ids[$id] = [$price, CIBlockElement::GetByID($id)->Fetch()['XML_ID']];
        }
        expect((new CIBlockProperty())->Update((int) $property['ID'], ['NAME' => 'Editor price label']))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $changed = ContentMigrationFixture::properties($block)['PRICE_KOPECKS'];
        expect($changed['ID'])->toBe($property['ID'])
            ->and($changed['NAME'])->toBe('Editor price label')
            ->and($changed['PROPERTY_TYPE'])->toBe('S');
        foreach ($ids as $id => [$price, $uuid]) {
            expect(ContentFixture::value($block, $id, 'PRICE_KOPECKS'))->toBe($price)
                ->and(ContentFixture::value($block, $id, 'NAME_EN'))->toBe('Retained translation')
                ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Retained editor name')
                ->and(CIBlockElement::GetByID($id)->Fetch()['XML_ID'])->toBe($uuid);
        }
        $max = (int) $element->Add(['IBLOCK_ID' => $block, 'ACTIVE' => 'N', 'NAME' => 'Max price', 'PROPERTY_VALUES' => ['PRICE_KOPECKS' => '9007199254740991']]);
        expect($max)->toBeGreaterThan(0)
            ->and(ContentFixture::value($block, $max, 'PRICE_KOPECKS'))->toBe('9007199254740991')
            ->and($element->Update($max, ['PROPERTY_VALUES' => ['PRICE_KOPECKS' => '9007199254740990']]))->toBeTrue()
            ->and(ContentFixture::value($block, $max, 'PRICE_KOPECKS'))->toBe('9007199254740990');
        $migration = new Sprint\Migration\ContentPricePrecision20261120000002();
        $migration->up();
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeFalse()
            ->and(ContentFixture::value($block, $max, 'PRICE_KOPECKS'))->toBe('9007199254740990')
            ->and(fn() => $migration->down())->toThrow(RuntimeException::class)
            ->and(ContentFixture::value($block, $max, 'PRICE_KOPECKS'))->toBe('9007199254740990');
    });
});

it('preflights conflicting price metadata and resumes after a native update veto without changing content', function (array $conflict): void {
    ContentMigrationFixture::run(function (VersionManager $manager) use ($conflict): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $property = ContentMigrationFixture::properties($block)['PRICE_KOPECKS'];
        expect((new CIBlockProperty())->Update((int) $property['ID'], $conflict))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeFalse();
        foreach ($conflict as $key => $value) {
            expect(ContentMigrationFixture::properties($block)['PRICE_KOPECKS'][$key])->toBe($value);
        }
        expect((new CIBlockProperty())->Update((int) $property['ID'], ['PROPERTY_TYPE' => 'N', 'MULTIPLE' => 'N', 'USER_TYPE' => '']))->toBeTrue();
        $handler = EventManager::getInstance()->addEventHandlerCompatible('iblock', 'OnBeforeIBlockPropertyUpdate', static function (array &$fields) use ($property): bool {
            return (int) ($fields['ID'] ?? 0) !== (int) $property['ID'];
        });
        try {
            expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeFalse()
                ->and(ContentMigrationFixture::properties($block)['PRICE_KOPECKS']['PROPERTY_TYPE'])->toBe('N');
        } finally {
            EventManager::getInstance()->removeEventHandler('iblock', 'OnBeforeIBlockPropertyUpdate', $handler);
        }
        (new Sprint\Migration\ContentPricePrecision20261120000002())->up();
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue()
            ->and(ContentMigrationFixture::properties($block)['PRICE_KOPECKS']['PROPERTY_TYPE'])->toBe('S');
    });
})->with([
    'wrong user type' => [['USER_TYPE' => 'HTML']],
    'wrong multiplicity' => [['MULTIPLE' => 'Y']],
    'wrong type' => [['PROPERTY_TYPE' => 'E']],
]);

it('refuses invalid historical prices before changing metadata or any editor value', function (string $invalid): void {
    ContentMigrationFixture::run(function (VersionManager $manager) use ($invalid): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $element = new CIBlockElement();
        $good = (int) $element->Add(['IBLOCK_ID' => $block, 'ACTIVE' => 'N', 'NAME' => 'Good', 'PROPERTY_VALUES' => ['PRICE_KOPECKS' => '100']]);
        $bad = (int) $element->Add(['IBLOCK_ID' => $block, 'ACTIVE' => 'N', 'NAME' => 'Historical', 'PROPERTY_VALUES' => ['PRICE_KOPECKS' => $invalid]]);
        expect($good)->toBeGreaterThan(0)->and($bad)->toBeGreaterThan(0);
        $before = ContentFixture::value($block, $bad, 'PRICE_KOPECKS');
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeFalse()
            ->and(ContentMigrationFixture::properties($block)['PRICE_KOPECKS']['PROPERTY_TYPE'])->toBe('N')
            ->and(ContentFixture::value($block, $good, 'PRICE_KOPECKS'))->toBe('100')
            ->and(ContentFixture::value($block, $bad, 'PRICE_KOPECKS'))->toBe($before);
    });
})->with(['1.5', '-1']);

it('resumes exact prices after interruption between native setters following the physical storage upgrade', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $property = ContentMigrationFixture::properties($block)['PRICE_KOPECKS'];
        expect((new CIBlockProperty())->Update((int) $property['ID'], ['NAME' => 'Retained price label']))->toBeTrue();
        $ids = [];
        foreach (['100', '200', '300'] as $price) {
            $id = (int) (new CIBlockElement())->Add([
                'IBLOCK_ID' => $block, 'ACTIVE' => 'N', 'NAME' => 'Retained editor value',
                'PROPERTY_VALUES' => ['PRICE_KOPECKS' => $price, 'NAME_EN' => 'Retained translation'],
            ]);
            expect($id)->toBeGreaterThan(0);
            $ids[$id] = [$price, CIBlockElement::GetByID($id)->Fetch()['XML_ID']];
        }
        $writes = 0;
        $handler = EventManager::getInstance()->addEventHandlerCompatible('iblock', 'OnIBlockElementSetPropertyValuesEx', static function (int $id, int $iblock, array $values) use ($block, &$writes): void {
            if ($iblock === $block && array_key_exists('PRICE_KOPECKS', $values) && ++$writes === 2) {
                throw new RuntimeException('Interrupted after first normalized price');
            }
        });
        try {
            expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeFalse()
                ->and($manager->getLastException()?->getMessage())->toBe('Interrupted after first normalized price')
                ->and($writes)->toBe(2)
                ->and(ContentMigrationFixture::properties($block)['PRICE_KOPECKS']['PROPERTY_TYPE'])->toBe('S')
                ->and($manager->getVersionTable()->getRecords())->toHaveCount(1);
            $raw = Bitrix\Main\Application::getConnection()->query(
                'SELECT PROPERTY_' . (int) $property['ID'] . " AS PRICE FROM b_iblock_element_prop_s$block ORDER BY IBLOCK_ELEMENT_ID",
            )->fetchAll();
            expect(array_column($raw, 'PRICE'))->toBe(['100', '200.0000', '300.0000']);
        } finally {
            EventManager::getInstance()->removeEventHandler('iblock', 'OnIBlockElementSetPropertyValuesEx', $handler);
        }
        expect($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue()
            ->and($manager->getVersionTable()->getRecords())->toHaveCount(2);
        $changed = ContentMigrationFixture::properties($block)['PRICE_KOPECKS'];
        expect($changed['ID'])->toBe($property['ID'])
            ->and($changed['NAME'])->toBe('Retained price label')
            ->and($changed['PROPERTY_TYPE'])->toBe('S');
        $raw = Bitrix\Main\Application::getConnection()->query(
            'SELECT PROPERTY_' . (int) $property['ID'] . " AS PRICE FROM b_iblock_element_prop_s$block ORDER BY IBLOCK_ELEMENT_ID",
        )->fetchAll();
        expect(array_column($raw, 'PRICE'))->toBe(['100', '200', '300']);
        foreach ($ids as $id => [$price, $uuid]) {
            expect(ContentFixture::value($block, $id, 'PRICE_KOPECKS'))->toBe($price)
                ->and(ContentFixture::value($block, $id, 'NAME_EN'))->toBe('Retained translation')
                ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Retained editor value')
                ->and(CIBlockElement::GetByID($id)->Fetch()['XML_ID'])->toBe($uuid);
        }
    });
});

it('refuses precision DDL inside an existing caller transaction even when that caller already owns the content lock', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        require_once '/app/local/php_interface/migrations/ContentPricePrecision20261120000002.php';
        $block = ContentMigrationFixture::blocks()['events'];
        $db = Bitrix\Main\Application::getConnection();
        $db->startTransaction();
        try {
            $id = (int) (new CIBlockElement())->Add(['IBLOCK_ID' => $block, 'ACTIVE' => 'N', 'NAME' => 'Uncommitted draft', 'PROPERTY_VALUES' => ['PRICE_KOPECKS' => '100']]);
            expect($id)->toBeGreaterThan(0)
                ->and(fn() => (new Sprint\Migration\ContentPricePrecision20261120000002())->up())->toThrow(DomainException::class)
                ->and(ContentMigrationFixture::properties($block)['PRICE_KOPECKS']['PROPERTY_TYPE'])->toBe('N');
        } finally {
            $db->rollbackTransaction();
        }
        expect(CIBlockElement::GetByID($id)->Fetch())->toBeFalse();
    });
});

it('resumes after a real property creation failure with no duplicate blocks groups properties or history', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        $handler = EventManager::getInstance()->addEventHandlerCompatible('iblock', 'OnBeforeIBlockPropertyAdd', static function (array &$fields): void {
            if ($fields['CODE'] === 'PROGRAM_EN') {
                throw new RuntimeException('Content migration interruption fixture');
            }
        });
        try {
            expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeFalse()
                ->and($manager->getLastException()?->getMessage())->toBe('Content migration interruption fixture')
                ->and($manager->getVersionTable()->getRecords())->toHaveCount(0);
        } finally {
            EventManager::getInstance()->removeEventHandler('iblock', 'OnBeforeIBlockPropertyAdd', $handler);
        }
        $blocks = ContentMigrationFixture::blocks();
        expect($blocks)->toHaveCount(5);
        $groups = array_map(static fn(string $code) => (int) CGroup::GetIDByCode($code), ContentMigrationFixture::GROUPS);
        $propertyId = (int) ContentMigrationFixture::properties($blocks['cities'])['NAME_EN']['ID'];
        expect((new CIBlockProperty())->Update($propertyId, ['NAME' => 'Label after interruption']))->toBeTrue();
        $city = (int) (new CIBlockElement())->Add(['IBLOCK_ID' => $blocks['cities'], 'NAME' => 'Retained after interruption']);
        expect($city)->toBeGreaterThan(0);
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and(ContentMigrationFixture::blocks())->toBe($blocks)
            ->and($manager->getVersionTable()->getRecords())->toHaveCount(1)
            ->and(array_map(static fn(string $code) => (int) CGroup::GetIDByCode($code), ContentMigrationFixture::GROUPS))->toBe($groups)
            ->and(ContentMigrationFixture::properties($blocks['cities'])['NAME_EN']['ID'])->toBe((string) $propertyId)
            ->and(ContentMigrationFixture::properties($blocks['cities'])['NAME_EN']['NAME'])->toBe('Label after interruption')
            ->and(CIBlockElement::GetByID($city)->Fetch()['NAME'])->toBe('Retained after interruption')
            ->and(ContentMigrationFixture::properties($blocks['events']))->toHaveCount(16);
    });
});
