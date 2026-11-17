<?php

declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\ModuleTable;
use EventHub\Content\Tests\Support\Cms;

beforeAll(fn() => Cms::boot());

it('installs, loads through D7, uninstalls only its state and installs again', function (): void {
    $installer = CModule::CreateModuleObject('eventhub.content');
    expect($installer)->toBeInstanceOf(CModule::class);
    $wasInstalled = ModuleManager::isModuleInstalled('eventhub.content');
    Option::set('eventhub.test_sentinel', 'preserve', 'untouched');
    try {
        $installer->DoInstall();
        $installer->DoInstall();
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
