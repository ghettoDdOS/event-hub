<?php

declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Sprint\Migration\VersionConfig;
use Sprint\Migration\VersionManager;
use EventHub\Content\Tests\Support\Cms;

beforeAll(fn() => Cms::boot());

it('runs a locked migration once with read-only local and retains an edited value on repeat', function (): void {
    expect(Loader::includeModule('sprint.migration'))->toBeTrue();
    expect(Sprint\Migration\Module::getVersion())->toBe('5.16.1')
        ->and(is_writable('/var/www/html/local'))->toBeFalse();
    $suffix = bin2hex(random_bytes(6));
    $key = 'compatibility_' . $suffix;
    $config = new VersionConfig('compatibility', [
        'migration_dir' => '/app/tests/Fixtures/migrations',
        'migration_dir_absolute' => true,
        'migration_table' => 'eh_gate_versions_' . $suffix,
        'gate_option' => $key,
    ]);
    $manager = new VersionManager($config);
    try {
        expect($manager->startMigration('Compatibility20261120000001'))->toBeTrue()
            ->and(Option::get('eventhub.content.gate', $key))->toBe('created')
            ->and($manager->getVersionTable()->getRecords())->toHaveCount(1);
        Option::set('eventhub.content.gate', $key, 'edited');
        expect($manager->startMigration('Compatibility20261120000001'))->toBeFalse()
            ->and(Option::get('eventhub.content.gate', $key))->toBe('edited')
            ->and($manager->getVersionTable()->getRecords())->toHaveCount(1);
    } finally {
        Option::delete('eventhub.content.gate', ['name' => $key]);
        $manager->getVersionTable()->dropTable();
    }
});

it('withholds raw migration output and exception traces from both CLI streams', function (): void {
    $run = static function (string $entrypoint): array {
        $table = 'eh_gate_failure_' . bin2hex(random_bytes(6));
        $process = proc_open(
            [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'memory_limit=512M', __DIR__ . '/../Fixtures/migration-failure/' . $entrypoint],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['CMS_GATE_MIGRATION_TABLE' => $table] + getenv(),
        );
        expect(is_resource($process))->toBeTrue();
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    };
    [$rawStatus, $rawStdout, $rawStderr] = $run('console.php');
    expect($rawStatus)->toBe(1)
        ->and($rawStdout)->toContain('CMS_GATE_SECRET_SENTINEL raw echo', 'CMS_GATE_SECRET_SENTINEL raw stdout', 'CMS_GATE_SECRET_SENTINEL exception')
        ->and($rawStderr)->toContain('CMS_GATE_SECRET_SENTINEL raw stderr');
    [$status, $stdout, $stderr] = $run('boundary.php');
    expect($status)->toBe(1)
        ->and($stdout)->toBe('')
        ->and($stderr)->toBe("Migration operation failed; raw output withheld\n")
        ->and($stdout . $stderr)->not->toContain('CMS_GATE_SECRET_SENTINEL', 'Stack trace', '#0');
});
