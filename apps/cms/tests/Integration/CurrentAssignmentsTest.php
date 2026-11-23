<?php

declare(strict_types=1);

use EventHub\Content\CurrentAssignments;
use EventHub\Content\ContentLock;
use Bitrix\Main\Application;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\ContentProcess;
use EventHub\Content\Tests\Support\DirectoryHttp;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());
beforeEach(function (): void {
    $this->directoryFixture = new DirectoryHttp();
    $this->directoryFixture->state(['items' => [
        ['id' => 'opaque-A', 'displayName' => 'A'],
        ['id' => 'Organизатор-' . str_repeat('x', 110), 'displayName' => 'Opaque organizer'],
    ]]);
});
afterEach(fn() => $this->directoryFixture->close());

it('reads current opaque organizer assignments without snapshot or role caches and excludes never published drafts', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $uuid = CIBlockElement::GetByID($f['event'])->Fetch()['XML_ID'];
        ContentLock::finish();
        expect(fn() => CurrentAssignments::read($uuid))->toThrow(DomainException::class);
        expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        $opaque = 'Organизатор-' . str_repeat('x', 110);
        CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ['opaque-A', $opaque]]);
        ContentLock::finish();
        $first = CurrentAssignments::read($uuid);
        expect($first['eventId'])->toBe($uuid)
            ->and($first['organizerIds'])->toBe(['opaque-A', $opaque])
            ->and($first['checkedAt'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D');
        expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'N']))->toBeTrue();
        CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => [$opaque]]);
        ContentLock::finish();
        expect(CurrentAssignments::read($uuid)['organizerIds'])->toBe([$opaque]);
        CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => false]);
        ContentLock::finish();
        expect(CurrentAssignments::read($uuid)['organizerIds'])->toBe([])
            ->and(fn() => CurrentAssignments::read("x' OR 1=1"))->toThrow(DomainException::class)
            ->and(fn() => CurrentAssignments::read(CIBlockElement::GetByID($f['city'])->Fetch()['XML_ID']))->toThrow(DomainException::class);
    });
});

it('refuses current rights while another native writer owns the content graph or the caller has a stale transaction', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ['opaque-A']]);
        $uuid = CIBlockElement::GetByID($f['event'])->Fetch()['XML_ID'];
        ContentLock::finish();
        $writer = new ContentProcess();
        try {
            expect($writer->command(['action' => 'acquire'])['ok'])->toBeTrue()
                ->and(fn() => CurrentAssignments::read($uuid))->toThrow(DomainException::class);
            expect($writer->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and(CurrentAssignments::read($uuid)['organizerIds'])->toBe(['opaque-A']);
        } finally {
            $writer->close();
        }
        $db = Application::getConnection();
        $db->queryExecute('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            expect(fn() => CurrentAssignments::read($uuid))->toThrow(DomainException::class);
        } finally {
            $db->queryExecute('ROLLBACK');
        }
    });
});
