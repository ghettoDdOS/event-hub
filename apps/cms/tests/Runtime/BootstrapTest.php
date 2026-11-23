<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleTable;
use EventHub\Content\ContentLock;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\Runtime;

beforeAll(fn() => Cms::boot());

it('rejects readiness when an interrupted installation still needs recovery', function (): void {
    $marker = '/var/lib/eventhub-cms/install-started';
    expect(file_exists($marker))->toBeFalse();
    touch($marker);
    try {
        $preflight = Runtime::cli('preflight');
        $ready = Runtime::cli('ready');
        expect($preflight['code'])->toBe(1)
            ->and($preflight['errors'])->toContain('Partial installation')
            ->and($ready['code'])->toBe(1)
            ->and($ready['errors'])->toContain('Partial installation')
            ->and(file_exists($marker))->toBeTrue();
    } finally {
        unlink($marker);
    }
    expect(Runtime::cli('ready')['code'])->toBe(0);
});

it('preserves administrator password and unrelated data across repeated configuration', function (): void {
    $db = Application::getConnection();
    $password = $db->query('SELECT PASSWORD FROM b_user WHERE ID = 1')->fetch()['PASSWORD'];
    $upload = '/var/www/html/upload/eventhub-runtime-test.txt';
    expect(file_exists($upload))->toBeFalse();
    Option::set('eventhub.runtime_test', 'preserve', 'untouched');
    file_put_contents($upload, 'persistent upload');
    try {
        expect(\Bitrix\Main\Loader::includeModule('eventhub.content'))->toBeTrue();
        ContentLock::acquire();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            expect(Runtime::cli('preflight')['output'])->toBe("installed\n")
                ->and(Runtime::run('/app/bootstrap/finalize-files.php')['code'])->toBe(0)
                ->and(Runtime::cli('configure')['code'])->toBe(0)
                ->and(Runtime::cli('ready')['code'])->toBe(0);
        }
        $after = $db->query('SELECT PASSWORD FROM b_user WHERE ID = 1')->fetch()['PASSWORD'];
        $sentinel = $db->query("SELECT VALUE FROM b_option WHERE MODULE_ID = 'eventhub.runtime_test' AND NAME = 'preserve'")->fetch();
        expect(hash_equals($password, $after))->toBeTrue()
            ->and($sentinel['VALUE'])->toBe('untouched')
            ->and(file_get_contents($upload))->toBe('persistent upload')
            ->and(ModuleTable::getCount(['ID' => 'eventhub.content']))->toBe(1);
        $wrong = Runtime::cli('configure', ['CMS_ADMIN_PASSWORD' => 'deliberately-wrong-password']);
        $afterFailure = $db->query('SELECT PASSWORD FROM b_user WHERE ID = 1')->fetch()['PASSWORD'];
        expect($wrong['code'])->toBe(1)
            ->and($wrong['errors'])->toContain('passwords were not changed')
            ->and(hash_equals($password, $afterFailure))->toBeTrue()
            ->and(Runtime::cli('verify-admin')['code'])->toBe(0);
    } finally {
        Option::delete('eventhub.runtime_test');
        unlink($upload);
    }
});
