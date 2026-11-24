<?php

declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\ModuleTable;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('installs, loads through D7, uninstalls only its state and installs again', function (): void {
    $installer = CModule::CreateModuleObject('eventhub.content');
    expect($installer)->toBeInstanceOf(CModule::class);
    $wasInstalled = ModuleManager::isModuleInstalled('eventhub.content');
    Option::set('eventhub.test_sentinel', 'preserve', 'untouched');
    try {
        $installer->DoInstall();
        $installer->DoInstall();
        $connection = Application::getConnection();
        foreach ([
            'b_eventhub_content_protection',
            'b_eventhub_content_snapshot',
            'b_eventhub_content_snapshot_item',
            'b_eventhub_content_organizer_binding',
        ] as $table) {
            expect($connection->isTableExists($table))->toBeTrue();
            $engine = $connection->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'")->fetch();
            expect($engine['ENGINE'])->toBe('InnoDB');
        }
        expect((int) $connection->query("SELECT COUNT(*) AS TOTAL FROM b_module_to_module WHERE TO_MODULE_ID = 'eventhub.content'")->fetch()['TOTAL'])->toBe(24);
        expect(ModuleManager::isModuleInstalled('eventhub.content'))->toBeTrue()
            ->and(Loader::includeModule('eventhub.content'))->toBeTrue()
            ->and(class_exists(\EventHub\Content\Module::class))->toBeTrue()
            ->and(ModuleTable::getCount(['ID' => 'eventhub.content']))->toBe(1);
        $process = proc_open(
            [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'memory_limit=512M', '/app/tests/Support/probe-autoload.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        expect(is_resource($process))->toBeTrue();
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0)
            ->and(trim($output))->toBe('D7 autoload verified')
            ->and($errors)->toBe('');
        Option::set('eventhub.content', 'test_setting', 'owned');
        $installer->DoUninstall();
        $installer->DoUninstall();
        expect(ModuleManager::isModuleInstalled('eventhub.content'))->toBeFalse()
            ->and((int) $connection->query("SELECT COUNT(*) AS TOTAL FROM b_module_to_module WHERE TO_MODULE_ID = 'eventhub.content'")->fetch()['TOTAL'])->toBe(0)
            ->and(Option::get('eventhub.content', 'test_setting', 'absent'))->toBe('absent')
            ->and(Option::get('eventhub.test_sentinel', 'preserve'))->toBe('untouched');
        $installer->DoInstall();
        expect(Loader::includeModule('eventhub.content'))->toBeTrue()
            ->and(ModuleTable::getCount(['ID' => 'eventhub.content']))->toBe(1);
    } finally {
        if ($installer instanceof CModule) {
            if ($wasInstalled) {
                $installer->DoInstall();
            } else {
                $installer->DoUninstall();
            }
        }
        Option::delete('eventhub.test_sentinel');
    }
});

it('preserves never published editor content and foreign settings through uninstall and reinstall', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        $installer = CModule::CreateModuleObject('eventhub.content');
        $installer->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $before = [];
        foreach (['event', 'city', 'venue', 'speaker', 'topic'] as $key) {
            $before[$key] = CIBlockElement::GetByID($f[$key])->Fetch();
        }
        CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['NAME_EN' => 'Manual editor translation']);
        Option::set('eventhub.test_sentinel', 'preserve', 'retained');
        try {
            $installer->DoUninstall();
            expect(ModuleTable::getByPrimary('eventhub.content')->fetch())->toBeFalse()
                ->and(ContentMigrationFixture::blocks())->toBe($f['blocks']);
            $installer->DoInstall();
            foreach ($before as $key => $row) {
                expect(CIBlockElement::GetByID($f[$key])->Fetch())->toEqual($row);
            }
            expect(ContentFixture::value($f['blocks']['events'], $f['event'], 'NAME_EN'))->toBe('Manual editor translation')
                ->and(Option::get('eventhub.test_sentinel', 'preserve'))->toBe('retained');
        } finally {
            $installer->DoInstall();
            Option::delete('eventhub.test_sentinel');
        }
    });
});

it('does not implicitly commit a caller transaction during schema installation', function (): void {
    $installer = CModule::CreateModuleObject('eventhub.content');
    $installer->DoInstall();
    $db = Application::getConnection();
    $name = 'install_tx_' . bin2hex(random_bytes(6));
    try {
        $db->startTransaction();
        try {
            Option::set('eventhub.test_sentinel', $name, 'uncommitted');
            expect(fn() => $installer->DoInstall())->toThrow(DomainException::class);
        } finally {
            $db->rollbackTransaction();
        }
        expect($db->query("SELECT VALUE FROM b_option WHERE MODULE_ID='eventhub.test_sentinel' AND NAME='$name'")->fetch())->toBeFalse();
    } finally {
        Option::delete('eventhub.test_sentinel', ['name' => $name]);
    }
});
