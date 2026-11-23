<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use EventHub\Content\ContentLock;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\ContentProcess;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('orders publication and deletion on both sides of the outer transaction without stale permissions', function (bool $deleteFirst, string $end): void {
    ContentMigrationFixture::run(function (VersionManager $manager) use ($deleteFirst, $end): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        ContentLock::finish();
        $first = new ContentProcess();
        $second = new ContentProcess();
        $publish = ['action' => 'update', 'id' => $f['event'], 'fields' => ['ACTIVE' => 'Y', 'NAME' => 'Published race', 'PROPERTY_VALUES' => $f['values']]];
        $delete = ['action' => 'delete', 'id' => $f['event']];
        try {
            expect($first->command(['action' => 'acquire'])['ok'])->toBeTrue()
                ->and($first->command(['action' => 'begin'])['ok'])->toBeTrue()
                ->and($first->command($deleteFirst ? $delete : $publish)['result'])->toBeTrue();
            $second->send($deleteFirst ? $publish : $delete);
            expect($second->read())->toBe(['entered' => $deleteFirst ? 'update' : 'delete']);
            $second->awaitLockWait();
            expect($first->command(['action' => $end])['ok'])->toBeTrue()
                ->and($second->waiting())->toBeTrue()
                ->and($first->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and($second->read())->toBe(['ok' => true, 'result' => $end === 'rollback'])
                ->and($second->command(['action' => 'finish'])['ok'])->toBeTrue();
            $exists = $deleteFirst ? $end === 'rollback' : $end === 'commit';
            $row = CIBlockElement::GetByID($f['event'])->Fetch();
            expect($row !== false)->toBe($exists);
            if ($exists) {
                expect($row['ACTIVE'])->toBe('Y')
                    ->and(Application::getConnection()->query("SELECT EVENT_UUID FROM b_eventhub_content_protection WHERE ELEMENT_ID={$f['event']}")->fetch()['EVENT_UUID'])->toBe($row['XML_ID']);
            }
        } finally {
            $first->close();
            $second->close();
        }
    });
})->with([
    'publish commit' => [false, 'commit'],
    'publish rollback' => [false, 'rollback'],
    'delete commit' => [true, 'commit'],
    'delete rollback' => [true, 'rollback'],
]);

it('serializes dictionary mutation or deletion with creation of a protected event reference', function (bool $referenceFirst, bool $remove): void {
    ContentMigrationFixture::run(function (VersionManager $manager) use ($referenceFirst, $remove): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $topic = (int) (new CIBlockElement())->Add(['IBLOCK_ID' => $f['blocks']['topics'], 'NAME' => 'Concurrent topic', 'PROPERTY_VALUES' => ['NAME_EN' => 'Concurrent topic']]);
        expect($topic)->toBeGreaterThan(0)
            ->and((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
        ContentLock::finish();
        $first = new ContentProcess();
        $second = new ContentProcess();
        $reference = ['action' => 'set', 'id' => $f['event'], 'block' => $f['blocks']['events'], 'values' => ['TOPICS' => [$topic]]];
        $mutation = $remove
            ? ['action' => 'delete', 'id' => $topic]
            : ['action' => 'set', 'id' => $topic, 'block' => $f['blocks']['topics'], 'values' => ['NAME_EN' => '']];
        try {
            expect($first->command(['action' => 'acquire'])['ok'])->toBeTrue()
                ->and($first->command(['action' => 'begin'])['ok'])->toBeTrue()
                ->and($first->command($referenceFirst ? $reference : $mutation)['ok'])->toBeTrue();
            $secondCommand = $referenceFirst ? $mutation : $reference;
            $second->send($secondCommand);
            expect($second->read())->toBe(['entered' => $secondCommand['action']]);
            $second->awaitLockWait();
            expect($first->command(['action' => 'commit'])['ok'])->toBeTrue()
                ->and($second->waiting())->toBeTrue()
                ->and($first->command(['action' => 'finish'])['ok'])->toBeTrue();
            $result = $second->read();
            expect($secondCommand['action'] === 'delete' ? $result['result'] : $result['ok'])->toBeFalse();
            expect($second->command(['action' => 'finish'])['ok'])->toBeTrue();
            if ($referenceFirst) {
                expect(ContentFixture::value($f['blocks']['events'], $f['event'], 'TOPICS'))->toBe((string) $topic)
                    ->and(ContentFixture::value($f['blocks']['topics'], $topic, 'NAME_EN'))->toBe('Concurrent topic');
            } else {
                expect(ContentFixture::value($f['blocks']['events'], $f['event'], 'TOPICS'))->toBe((string) $f['topic']);
            }
        } finally {
            $first->close();
            $second->close();
        }
    });
})->with([
    'reference then delete' => [true, true],
    'delete then reference' => [false, true],
    'reference then incomplete translation' => [true, false],
    'incomplete translation then reference' => [false, false],
]);

it('orders uninstall with first publication and refuses a writer that loaded handlers before uninstall', function (bool $uninstallFirst): void {
    ContentMigrationFixture::run(function (VersionManager $manager) use ($uninstallFirst): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        ContentLock::finish();
        $first = new ContentProcess();
        $second = new ContentProcess();
        $publish = ['action' => 'update', 'id' => $f['event'], 'fields' => ['ACTIVE' => 'Y']];
        $uninstall = ['action' => 'uninstall'];
        try {
            expect($first->command(['action' => 'acquire'])['ok'])->toBeTrue();
            $second->send($uninstallFirst ? $publish : $uninstall);
            expect($second->read())->toBe(['entered' => $uninstallFirst ? 'update' : 'uninstall']);
            $second->awaitLockWait();
            expect($first->command($uninstallFirst ? $uninstall : $publish)['ok'])->toBeTrue()
                ->and($first->command(['action' => 'finish'])['ok'])->toBeTrue();
            $result = $second->read();
            expect($uninstallFirst ? $result['result'] : $result['ok'])->toBeFalse();
        } finally {
            $first->close();
            $second->close();
            CModule::CreateModuleObject('eventhub.content')->DoInstall();
        }
    });
})->with(['uninstall first' => [true], 'publication first' => [false]]);

it('upgrades prices only after the concurrent editors outer commit without overwriting their latest value', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        ContentLock::finish();
        $editor = new ContentProcess();
        $upgrade = new ContentProcess();
        try {
            expect($editor->command(['action' => 'acquire'])['ok'])->toBeTrue()
                ->and($editor->command(['action' => 'begin'])['ok'])->toBeTrue()
                ->and($editor->command(['action' => 'set', 'id' => $f['event'], 'block' => $f['blocks']['events'], 'values' => ['PRICE_KOPECKS' => '999']])['ok'])->toBeTrue();
            $upgrade->send(['action' => 'price-migration']);
            expect($upgrade->read())->toBe(['entered' => 'price-migration']);
            $upgrade->awaitLockWait();
            expect($editor->command(['action' => 'commit'])['ok'])->toBeTrue()
                ->and($upgrade->waiting())->toBeTrue()
                ->and($editor->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and($upgrade->read()['ok'])->toBeTrue()
                ->and($upgrade->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'PRICE_KOPECKS'))->toBe('999');
        } finally {
            $editor->close();
            $upgrade->close();
        }
    });
});

it('refuses a setter whose native numeric metadata was selected before a concurrent precision upgrade and accepts an exact retry', function (bool $single): void {
    ContentMigrationFixture::run(function (VersionManager $manager) use ($single): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        ContentLock::finish();
        $upgrade = new ContentProcess();
        $editor = new ContentProcess();
        $command = $single
            ? ['action' => 'set-single', 'id' => $f['event'], 'block' => $f['blocks']['events'], 'code' => 'PRICE_KOPECKS', 'value' => '9007199254740991']
            : ['action' => 'set', 'id' => $f['event'], 'block' => $f['blocks']['events'], 'values' => ['PRICE_KOPECKS' => '9007199254740991']];
        try {
            expect($upgrade->command(['action' => 'acquire'])['ok'])->toBeTrue();
            $editor->send($command);
            expect($editor->read())->toBe(['entered' => $command['action']]);
            $editor->awaitLockWait();
            expect($upgrade->command(['action' => 'price-migration'])['ok'])->toBeTrue()
                ->and($upgrade->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and($editor->read()['ok'])->toBeFalse()
                ->and($editor->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'PRICE_KOPECKS'))->toBe('100')
                ->and($editor->command($command)['ok'])->toBeTrue()
                ->and($editor->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and(ContentFixture::value($f['blocks']['events'], $f['event'], 'PRICE_KOPECKS'))->toBe('9007199254740991');
        } finally {
            $upgrade->close();
            $editor->close();
        }
    });
})->with(['single native setter' => [true], 'patch native setter' => [false]]);

it('serializes containing iblock deletion against publication before either can remove protected content', function (bool $deleteFirst): void {
    ContentMigrationFixture::run(function (VersionManager $manager) use ($deleteFirst): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        ContentLock::finish();
        $first = new ContentProcess();
        $second = new ContentProcess();
        $delete = ['action' => 'iblock-delete', 'id' => $f['blocks']['events']];
        $publish = ['action' => 'update', 'id' => $f['event'], 'fields' => ['ACTIVE' => 'Y', 'NAME' => 'Concurrent publication', 'PROPERTY_VALUES' => $f['values']]];
        try {
            expect($first->command(['action' => 'acquire'])['ok'])->toBeTrue();
            $second->send($deleteFirst ? $publish : $delete);
            expect($second->read())->toBe(['entered' => $deleteFirst ? 'update' : 'iblock-delete']);
            $second->awaitLockWait();
            expect($first->command($deleteFirst ? $delete : $publish)['result'])->toBeTrue()
                ->and($first->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and($second->read())->toBe(['ok' => true, 'result' => false])
                ->and($second->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and(CIBlockElement::GetByID($f['event'])->Fetch() !== false)->toBe(!$deleteFirst);
        } finally {
            $first->close();
            $second->close();
        }
    });
})->with(['delete iblock first' => [true], 'publish first' => [false]]);
