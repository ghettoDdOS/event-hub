<?php

declare(strict_types=1);

use EventHub\Content\OrganizerBindings;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\ContentUsers;
use EventHub\Content\Tests\Support\DirectoryHttp;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('verifies every changed organizer selection before native writes and preserves assignments and other fields on refusal', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $server = new DirectoryHttp();
        try {
            $server->state(['items' => [['id' => 'opaque-A', 'displayName' => 'A'], ['id' => 'opaque-B', 'displayName' => 'B']], 'remaining' => 2]);
            $element = new CIBlockElement();
            expect($element->Update($f['event'], ['PROPERTY_VALUES' => $f['values'] + ['ORGANIZERS' => ['opaque-A', 'opaque-B']]]))->toBeTrue();
            expect(CIBlockElement::GetProperty($f['blocks']['events'], $f['event'], [], ['CODE' => 'ORGANIZERS'])->Fetch()['VALUE'])->toBe('opaque-A');
            $server->state(['items' => [], 'status' => 503]);
            expect($element->Update($f['event'], ['NAME' => 'Must remain', 'PROPERTY_VALUES' => $f['values'] + ['ORGANIZERS' => ['unknown']]]))->toBeFalse()
                ->and(CIBlockElement::GetByID($f['event'])->Fetch()['NAME'])->toBe('Same name');
            $GLOBALS['APPLICATION']->ResetException();
            expect(fn() => CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ['unknown']]))->toThrow(DomainException::class)
                ->and(fn() => CIBlockElement::SetPropertyValues($f['event'], $f['blocks']['events'], ['unknown'], 'organizers'))->toThrow(DomainException::class);
            expect((int) $element->Add(['IBLOCK_ID' => $f['blocks']['events'], 'NAME' => 'Unverified draft', 'ACTIVE' => 'N', 'PROPERTY_VALUES' => ['ORGANIZERS' => ['unknown']]]))->toBe(0);
            $GLOBALS['APPLICATION']->ResetException();
            expect($element->Update($f['event'], ['NAME' => 'Ordinary edit while IAM is down']))->toBeTrue();
            CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => false]);
            expect(EventHub\Content\ContentState::load($f['event'])['PROPERTIES']['ORGANIZERS'])->toBe([]);
        } finally {
            $server->close();
        }
    });
});

it('allows only a CMS administrator to bind exact active identities without granting any CMS groups or using email matching', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $users = new ContentUsers();
        $server = new DirectoryHttp();
        try {
            $organizer = $users->account('organizer');
            $marketer = $users->account('marketer');
            $groups = CUser::GetUserGroup($organizer['id']);
            OrganizerBindings::bind($organizer['id'], 'opaque-A');
            expect(OrganizerBindings::get($organizer['id']))->toBe('opaque-A')
                ->and(CUser::GetUserGroup($organizer['id']))->toBe($groups);
            $users->as($marketer, function () use ($organizer): void {
                expect(fn() => OrganizerBindings::bind($organizer['id'], 'opaque-A'))->toThrow(DomainException::class)
                    ->and(fn() => OrganizerBindings::unbind($organizer['id']))->toThrow(DomainException::class);
            });
            $server->state(['items' => []]);
            expect(fn() => OrganizerBindings::bind($organizer['id'], 'revoked'))->toThrow(DomainException::class)
                ->and(OrganizerBindings::get($organizer['id']))->toBe('opaque-A')
                ->and(CUser::GetUserGroup($organizer['id']))->toBe($groups);
            OrganizerBindings::unbind($organizer['id']);
            expect(OrganizerBindings::get($organizer['id']))->toBeNull();
        } finally {
            $server->close();
            $users->close();
        }
    });
});

it('does not reuse a completed native operation verification when the same writer later enters another update', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $directory = new DirectoryHttp();
        $events = Bitrix\Main\EventManager::getInstance();
        $handler = null;
        try {
            $directory->state(['items' => [['id' => 'opaque-A', 'displayName' => 'A'], ['id' => 'opaque-B', 'displayName' => 'B']]]);
            $writer = new CIBlockElement();
            expect($writer->Update($f['event'], ['PROPERTY_VALUES' => $f['values'] + ['ORGANIZERS' => ['opaque-B']]]))->toBeTrue();
            CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ['opaque-A']]);
            $directory->state(['items' => [['id' => 'opaque-A', 'displayName' => 'A']]]);
            $handler = $events->addEventHandlerCompatible('iblock', 'OnBeforeIBlockElementUpdate', static function (array &$fields) use ($f): bool {
                if ((int) $fields['ID'] === $f['event'] && ($fields['NAME'] ?? '') === 'Trigger stale verification') {
                    CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ['opaque-B']]);
                }
                return true;
            }, sort: 150);
            expect(fn() => $writer->Update($f['event'], ['NAME' => 'Trigger stale verification']))->toThrow(DomainException::class)
                ->and(EventHub\Content\ContentState::load($f['event'])['PROPERTIES']['ORGANIZERS'])->toBe(['opaque-A'])
                ->and(CIBlockElement::GetByID($f['event'])->Fetch()['NAME'])->toBe('Same name');
        } finally {
            if ($handler !== null) {
                $events->removeEventHandler('iblock', 'OnBeforeIBlockElementUpdate', $handler);
            }
            $directory->close();
        }
    });
});
