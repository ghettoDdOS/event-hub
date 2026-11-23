<?php

declare(strict_types=1);

use EventHub\Content\ContentAccess;
use EventHub\Content\OrganizerBindings;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\ContentUsers;
use EventHub\Content\Tests\Support\DirectoryHttp;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('permits only current assigned organizers to change capacity or hide and rejects request field substitution', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $users = new ContentUsers();
        $directory = new DirectoryHttp();
        try {
            $directory->state(['items' => [['id' => 'opaque-A', 'displayName' => 'A'], ['id' => 'opaque-B', 'displayName' => 'B']]]);
            $own = $users->account('organizer');
            $foreign = $users->account('organizer');
            $guest = $users->account('guest');
            OrganizerBindings::bind($own['id'], 'opaque-A');
            OrganizerBindings::bind($foreign['id'], 'opaque-B');
            CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ['opaque-A']]);
            expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
            $users->as($own, function () use ($f): void {
                ContentAccess::change($f['event'], ['capacity' => '15']);
                expect(ContentFixture::value($f['blocks']['events'], $f['event'], 'SEAT_CAPACITY'))->toBe('15');
                foreach ([
                    ['capacity' => '0'], ['capacity' => '1.5'], ['capacity' => '2147483648'],
                    ['hide' => 'N'], ['capacity' => '16', 'price' => '0'], ['ACTIVE' => 'Y'],
                    ['capacity' => '16', 'ORGANIZERS' => ['opaque-B']],
                ] as $fields) {
                    expect(fn() => ContentAccess::change($f['event'], $fields))->toThrow(DomainException::class);
                }
                expect(ContentFixture::value($f['blocks']['events'], $f['event'], 'SEAT_CAPACITY'))->toBe('15')
                    ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'PRICE_KOPECKS'))->toBe('100');
                ContentAccess::change($f['event'], ['hide' => 'Y']);
                expect(CIBlockElement::GetByID($f['event'])->Fetch()['ACTIVE'])->toBe('N');
            });
            foreach ([$foreign, $guest] as $account) {
                $users->as($account, function () use ($f): void {
                    expect(fn() => ContentAccess::change($f['event'], ['capacity' => '20']))->toThrow(DomainException::class);
                });
            }
            $directory->state(['items' => []]);
            $users->as($own, function () use ($f): void {
                expect(fn() => ContentAccess::change($f['event'], ['capacity' => '20']))->toThrow(DomainException::class);
            });
            $directory->state(['status' => 503]);
            $users->as($own, function () use ($f): void {
                expect(fn() => ContentAccess::change($f['event'], ['capacity' => '20']))->toThrow(DomainException::class);
            });
            expect((new CIBlockElement())->Update($f['event'], ['NAME' => 'Administrator during outage']))->toBeTrue()
                ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'SEAT_CAPACITY'))->toBe('15');
        } finally {
            $directory->close();
            $users->close();
        }
    });
});

it('closes native write, property, create and delete bypasses to non editors while keeping marketer edits and administrator structure rights', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $users = new ContentUsers();
        try {
            foreach (['guest', 'organizer'] as $role) {
                $account = $users->account($role);
                $users->as($account, function () use ($f): void {
                    expect((new CIBlockElement())->Update($f['event'], ['NAME' => 'Forged', 'ACTIVE' => 'Y']))->toBeFalse();
                    $GLOBALS['APPLICATION']->ResetException();
                    expect(fn() => CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['SEAT_CAPACITY' => '20']))->toThrow(DomainException::class)
                        ->and(fn() => CIBlockElement::SetPropertyValues($f['event'], $f['blocks']['events'], '0', 'PRICE_KOPECKS'))->toThrow(DomainException::class)
                        ->and((int) (new CIBlockElement())->Add(['IBLOCK_ID' => $f['blocks']['events'], 'NAME' => 'Forged draft', 'ACTIVE' => 'N']))->toBe(0)
                        ->and(CIBlockElement::Delete($f['event']))->toBeFalse()
                        ->and(CIBlock::Delete($f['blocks']['cities']))->toBeFalse();
                    $GLOBALS['APPLICATION']->ResetException();
                });
            }
            $marketer = $users->account('marketer');
            $users->as($marketer, function () use ($f): void {
                expect((new CIBlockElement())->Update($f['event'], ['NAME' => 'Marketer edit']))->toBeTrue();
                CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['SEAT_CAPACITY' => '12']);
                expect(CIBlock::Delete($f['blocks']['topics']))->toBeFalse();
                $GLOBALS['APPLICATION']->ResetException();
            });
            expect(CIBlockElement::GetByID($f['event'])->Fetch()['NAME'])->toBe('Marketer edit')
                ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'SEAT_CAPACITY'))->toBe('12')
                ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'PRICE_KOPECKS'))->toBe('100');
        } finally {
            $users->close();
        }
    });
});

it('rechecks local membership and account activity instead of trusting an already authenticated session and rolls back combined changes on veto', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $users = new ContentUsers();
        $directory = new DirectoryHttp();
        $events = Bitrix\Main\EventManager::getInstance();
        $veto = null;
        try {
            $own = $users->account('organizer');
            OrganizerBindings::bind($own['id'], 'opaque-A');
            CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ['opaque-A']]);
            expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
            $veto = $events->addEventHandlerCompatible('iblock', 'OnBeforeIBlockElementUpdate', static function (array &$fields) use ($f): bool {
                return (int) $fields['ID'] !== $f['event'] || ($fields['ACTIVE'] ?? '') !== 'N';
            }, sort: 150);
            $users->as($own, function () use ($f, $own): void {
                expect(fn() => ContentAccess::change($f['event'], ['capacity' => '18', 'hide' => 'Y']))->toThrow(DomainException::class)
                    ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'SEAT_CAPACITY'))->toBe('10')
                    ->and(CIBlockElement::GetByID($f['event'])->Fetch()['ACTIVE'])->toBe('Y')
                    ->and(fn() => CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['SEAT_CAPACITY' => '18']))->toThrow(DomainException::class);
                ContentAccess::change($f['event'], ['capacity' => '12']);
                Bitrix\Main\UserGroupTable::update(['USER_ID' => $own['id'], 'GROUP_ID' => $own['group']], [
                    'DATE_ACTIVE_TO' => Bitrix\Main\Type\DateTime::createFromTimestamp(time() - 60),
                ]);
                expect(fn() => ContentAccess::change($f['event'], ['capacity' => '20']))->toThrow(DomainException::class);
                Bitrix\Main\UserGroupTable::update(['USER_ID' => $own['id'], 'GROUP_ID' => $own['group']], ['DATE_ACTIVE_TO' => null]);
                expect((new CUser())->Update($own['id'], ['ACTIVE' => 'N']))->toBeTrue();
                expect(fn() => ContentAccess::change($f['event'], ['capacity' => '20']))->toThrow(DomainException::class)
                    ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'SEAT_CAPACITY'))->toBe('12');
            });
        } finally {
            if ($veto !== null) {
                $events->removeEventHandler('iblock', 'OnBeforeIBlockElementUpdate', $veto);
            }
            $directory->close();
            $users->close();
            $GLOBALS['APPLICATION']->ResetException();
        }
    });
});
