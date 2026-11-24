<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

use Bitrix\Main\Loader;
use Sprint\Migration\VersionConfig;
use Sprint\Migration\VersionManager;

final class ContentMigrationFixture
{
    public const VERSION = 'ContentStructure20261120000001';
    public const PRICE_VERSION = 'ContentPricePrecision20261120000002';
    public const GROUPS = ['eventhub_content_marketer', 'eventhub_content_organizer'];

    public static function run(callable $test): void
    {
        Cms::boot();
        if (!Loader::includeModule('iblock') || !Loader::includeModule('sprint.migration')) {
            throw new \RuntimeException('Content migration tests require iblock and the locked migration module');
        }
        $lock = fopen('/tmp/eventhub-content-migration-test.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Another content migration acceptance is running');
        }
        // This acceptance owns only an initially absent namespace, never existing content.
        if (\CIBlockType::GetList([], ['=ID' => 'eventhub'])->Fetch()
            || array_filter(self::GROUPS, static fn(string $code) => \CGroup::GetIDByCode($code))) {
            flock($lock, LOCK_UN);
            fclose($lock);
            throw new \RuntimeException('Content migration acceptance requires an unused eventhub type and role codes in the dedicated idle test database');
        }
        $manager = new VersionManager(new VersionConfig('content_acceptance', [
            'migration_dir' => '/app/local/php_interface/migrations',
            'migration_dir_absolute' => true,
            'migration_table' => 'eh_content_acceptance_' . bin2hex(random_bytes(6)),
        ]));
        try {
            $test($manager);
        } finally {
            $blocks = self::blocks();
            if ($blocks !== []) {
                \Bitrix\Main\Application::getConnection()->queryExecute(
                    'DELETE FROM b_eventhub_content_protection WHERE IBLOCK_ID IN (' . implode(',', $blocks) . ')',
                );
                // The fixture owns this initially empty namespace; remove references before dictionaries.
                foreach (['events', 'venues', 'speakers', 'topics', 'cities'] as $kind) {
                    if (isset($blocks[$kind]) && !\CIBlock::Delete($blocks[$kind])) {
                        throw new \RuntimeException('Test-owned content block cleanup failed');
                    }
                }
            }
            if (\CIBlockType::GetList([], ['=ID' => 'eventhub'])->Fetch() && !\CIBlockType::Delete('eventhub')) {
                throw new \RuntimeException('Test-owned content type cleanup failed');
            }
            foreach (self::GROUPS as $code) {
                $id = \CGroup::GetIDByCode($code);
                if ($id && !(new \CGroup())->Delete($id)) {
                    throw new \RuntimeException('Test-owned content group cleanup failed');
                }
            }
            $manager->getVersionTable()->dropTable();
            if (class_exists(\EventHub\Content\ContentLock::class)) {
                \EventHub\Content\ContentLock::finish();
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function blocks(): array
    {
        $blocks = [];
        $rows = \CIBlock::GetList([], ['TYPE' => 'eventhub', 'CHECK_PERMISSIONS' => 'N']);
        while ($row = $rows->Fetch()) {
            $blocks[$row['CODE']] = (int) $row['ID'];
        }
        ksort($blocks);

        return $blocks;
    }

    public static function properties(int $iblockId): array
    {
        $properties = [];
        $rows = \CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId]);
        while ($row = $rows->Fetch()) {
            $properties[$row['CODE']] = $row;
        }
        ksort($properties);

        return $properties;
    }
}
