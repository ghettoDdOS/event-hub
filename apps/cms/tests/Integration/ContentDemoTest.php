<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\EventManager;
use EventHub\Content\ContentLock;
use EventHub\Content\ContentState;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\Runtime;
use Sprint\Migration\VersionConfig;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('seeds bilingual demo states once and preserves all identities and manual editor changes on replay', function (): void {
    ContentMigrationFixture::run(function (VersionManager $structure): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($structure->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($structure->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $blocks = ContentMigrationFixture::blocks();
        $editorCity = (int) (new CIBlockElement())->Add(['IBLOCK_ID' => $blocks['cities'], 'NAME' => 'Editor city']);
        $allow = getenv('CMS_ALLOW_DEMO_CONTENT');
        putenv('CMS_ALLOW_DEMO_CONTENT=yes');
        $manager = new VersionManager(new VersionConfig('demo_acceptance', [
            'migration_dir' => '/app/local/php_interface/demo',
            'migration_dir_absolute' => true,
            'migration_table' => 'eh_demo_acceptance_' . bin2hex(random_bytes(6)),
        ]));
        try {
            expect($manager->startMigration('ContentDemo20261120000003'))->toBeTrue();
            $events = [];
            $rows = CIBlockElement::GetList([], ['IBLOCK_ID' => $blocks['events'], 'CHECK_PERMISSIONS' => 'N'], false, false, ['ID', 'CODE', 'XML_ID', 'ACTIVE']);
            while ($row = $rows->Fetch()) {
                $events[$row['CODE']] = $row;
            }
            expect($events)->toHaveCount(6)
                ->and((int) CIBlockElement::GetList([], ['IBLOCK_ID' => array_values($blocks), 'CHECK_PERMISSIONS' => 'N'], [], false))->toBe(13)
                ->and(CIBlockElement::GetByID($editorCity)->Fetch()['NAME'])->toBe('Editor city');
            foreach (['paid' => 'Y', 'free' => 'Y', 'future' => 'Y', 'hidden' => 'N', 'archived' => 'N', 'draft' => 'N'] as $code => $active) {
                $event = $events['eh-demo-' . $code];
                $state = ContentState::load((int) $event['ID']);
                expect($event['ACTIVE'])->toBe($active)
                    ->and($state['PROPERTIES']['NAME_EN'])->not->toBeEmpty()
                    ->and($state['PROPERTIES']['ARCHIVED'])->toBe($code === 'archived' ? 'Y' : 'N');
                if ($code !== 'draft') {
                    expect(Application::getConnection()->query('SELECT ELEMENT_ID FROM b_eventhub_content_protection WHERE ELEMENT_ID=' . (int) $event['ID'])->fetch())->not->toBeFalse()
                        ->and($state['PROPERTIES']['DESCRIPTION_RU'])->not->toBeEmpty()
                        ->and($state['PROPERTIES']['DESCRIPTION_EN'])->not->toBeEmpty()
                        ->and($state['PROPERTIES']['PROGRAM_RU'])->not->toBeEmpty()
                        ->and($state['PROPERTIES']['PROGRAM_EN'])->not->toBeEmpty();
                }
            }
            expect(ContentFixture::value($blocks['events'], (int) $events['eh-demo-paid']['ID'], 'PRICE_KOPECKS'))->toBe('150000')
                ->and(ContentFixture::value($blocks['events'], (int) $events['eh-demo-free']['ID'], 'PRICE_KOPECKS'))->toBe('0')
                ->and(strtotime(ContentFixture::value($blocks['events'], (int) $events['eh-demo-future']['ID'], 'REGISTRATION_OPENS_AT_UTC')))->toBeGreaterThan(time());
            $zones = [];
            $rows = CIBlockElement::GetList([], ['IBLOCK_ID' => $blocks['venues'], 'CHECK_PERMISSIONS' => 'N'], false, false, ['ID']);
            while ($row = $rows->Fetch()) {
                $zones[] = ContentFixture::value($blocks['venues'], (int) $row['ID'], 'TIMEZONE');
            }
            sort($zones);
            expect($zones)->toBe(['Asia/Novosibirsk', 'Europe/Berlin']);
            $paid = (int) $events['eh-demo-paid']['ID'];
            CIBlockElement::SetPropertyValuesEx($paid, $blocks['events'], ['DESCRIPTION_EN' => ContentFixture::html('<p>Manual editor translation</p>')]);
            (new Sprint\Migration\ContentDemo20261120000003())->up();
            expect(ContentFixture::value($blocks['events'], $paid, 'DESCRIPTION_EN')['TEXT'])->toBe('<p>Manual editor translation</p>')
                ->and((int) CIBlockElement::GetList([], ['IBLOCK_ID' => array_values($blocks), 'CHECK_PERMISSIONS' => 'N'], [], false))->toBe(13)
                ->and($manager->getVersionTable()->getRecords())->toHaveCount(1);
            foreach ($events as $row) {
                expect(CIBlockElement::GetByID((int) $row['ID'])->Fetch()['XML_ID'])->toBe($row['XML_ID']);
            }
        } finally {
            $manager->getVersionTable()->dropTable();
            putenv($allow === false ? 'CMS_ALLOW_DEMO_CONTENT' : 'CMS_ALLOW_DEMO_CONTENT=' . $allow);
        }
    });
});

it('rolls back an interrupted demo graph including publication markers and safely retries', function (): void {
    ContentMigrationFixture::run(function (VersionManager $structure): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($structure->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($structure->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $allow = getenv('CMS_ALLOW_DEMO_CONTENT');
        putenv('CMS_ALLOW_DEMO_CONTENT=yes');
        $manager = new VersionManager(new VersionConfig('demo_interruption', [
            'migration_dir' => '/app/local/php_interface/demo',
            'migration_dir_absolute' => true,
            'migration_table' => 'eh_demo_interruption_' . bin2hex(random_bytes(6)),
        ]));
        $events = EventManager::getInstance();
        $handler = $events->addEventHandlerCompatible('iblock', 'OnBeforeIBlockElementAdd', static fn(array &$fields): bool => ($fields['CODE'] ?? '') !== 'eh-demo-archived', false, 300);
        try {
            expect($manager->startMigration('ContentDemo20261120000003'))->toBeFalse()
                ->and($manager->getVersionTable()->getRecords())->toBe([])
                ->and((int) CIBlockElement::GetList([], ['IBLOCK_ID' => array_values(ContentMigrationFixture::blocks()), 'CHECK_PERMISSIONS' => 'N'], [], false))->toBe(0)
                ->and(Application::getConnection()->query('SELECT ELEMENT_ID FROM b_eventhub_content_protection LIMIT 1')->fetch())->toBeFalse();
            $events->removeEventHandler('iblock', 'OnBeforeIBlockElementAdd', $handler);
            $retry = $manager->startMigration('ContentDemo20261120000003');
            if (!$retry) {
                $error = $manager->getLastException();
                throw new RuntimeException('Demo retry refused: ' . ($error instanceof DomainException || ($error instanceof RuntimeException && str_ends_with($error->getFile(), '/demo/ContentDemo20261120000003.php')) ? $error->getMessage() : 'upstream diagnostics withheld'));
            }
            expect((int) CIBlockElement::GetList([], ['IBLOCK_ID' => array_values(ContentMigrationFixture::blocks()), 'CHECK_PERMISSIONS' => 'N'], [], false))->toBe(12);
        } finally {
            $events->removeEventHandler('iblock', 'OnBeforeIBlockElementAdd', $handler);
            $manager->getVersionTable()->dropTable();
            putenv($allow === false ? 'CMS_ALLOW_DEMO_CONTENT' : 'CMS_ALLOW_DEMO_CONTENT=' . $allow);
            $GLOBALS['APPLICATION']->ResetException();
        }
    });
});

it('requires explicit test opt in for the real demo command and records one separate history on repeat', function (): void {
    ContentMigrationFixture::run(function (VersionManager $structure): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($structure->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($structure->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $table = 'eventhub_content_demo_migrations';
        $db = Application::getConnection();
        expect($db->isTableExists($table))->toBeFalse();
        try {
            expect(Runtime::run('/app/bootstrap/migrations.php', ['demo'], ['CMS_ALLOW_DEMO_CONTENT' => ''])['code'])->toBe(1)
                ->and($db->isTableExists($table))->toBeFalse();
            foreach ([1, 2] as $attempt) {
                expect(Runtime::run('/app/bootstrap/migrations.php', ['demo'], ['CMS_ALLOW_DEMO_CONTENT' => 'yes'])['code'])->toBe(0);
            }
            expect((int) $db->query("SELECT COUNT(*) AS TOTAL FROM $table")->fetch()['TOTAL'])->toBe(1)
                ->and((int) CIBlockElement::GetList([], ['IBLOCK_ID' => array_values(ContentMigrationFixture::blocks()), 'CHECK_PERMISSIONS' => 'N'], [], false))->toBe(12);
        } finally {
            ContentLock::finish();
            if ($db->isTableExists($table)) {
                $manager = new VersionManager(new VersionConfig('demo_cleanup', ['migration_table' => $table]));
                $manager->getVersionTable()->dropTable();
            }
        }
    });
});

it('refuses demo execution outside the explicitly opted in test database names', function (string $database, string $allow, bool $permitted): void {
    \Bitrix\Main\Loader::includeModule('sprint.migration');
    require_once '/app/local/php_interface/demo/ContentDemo20261120000003.php';
    $original = getenv('CMS_ALLOW_DEMO_CONTENT');
    putenv('CMS_ALLOW_DEMO_CONTENT=' . $allow);
    try {
        $check = static fn() => Sprint\Migration\ContentDemo20261120000003::assertEnvironment($database);
        if ($permitted) {
            expect($check())->toBeNull();
        } else {
            expect($check)->toThrow(RuntimeException::class);
        }
    } finally {
        putenv($original === false ? 'CMS_ALLOW_DEMO_CONTENT' : 'CMS_ALLOW_DEMO_CONTENT=' . $original);
    }
})->with([
    'no opt in' => ['eventhub_test', '', false],
    'opt in is exact' => ['eventhub_test', 'true', false],
    'production name' => ['eventhub', 'yes', false],
    'suffix lookalike' => ['eventhub_test_backup', 'yes', false],
    'gate lookalike' => ['cms_gate_backup', 'yes', false],
    'isolated test' => ['eventhub_test', 'yes', true],
    'dedicated gate' => ['cms_gate', 'yes', true],
]);
