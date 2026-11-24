<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\IblockFixture;
use Bitrix\Main\ModuleManager;

beforeAll(fn() => Cms::boot());

it('keeps registered protections effective after repeated installation', function (): void {
    $installer = CModule::CreateModuleObject('eventhub.content');
    $installer->DoInstall();
    $installer->DoInstall();
    IblockFixture::run(function (IblockFixture $fixture): void {
        $protected = $fixture->element('Protected');
        $allowed = $fixture->element('Allowed');
        $connection = Application::getConnection();
        $connection->queryExecute("INSERT INTO b_eventhub_content_protection (ELEMENT_ID, IBLOCK_ID, EVENT_UUID, PROTECTED_AT) VALUES ($protected, {$fixture->iblockId}, '00000000-0000-4000-8000-000000000001', UTC_TIMESTAMP())");
        try {
            $installer = CModule::CreateModuleObject('eventhub.content');
            expect(fn() => $installer->DoUninstall())->toThrow(RuntimeException::class)
                ->and(ModuleManager::isModuleInstalled('eventhub.content'))->toBeTrue()
                ->and((int) $connection->query("SELECT COUNT(*) AS TOTAL FROM b_module_to_module WHERE TO_MODULE_ID = 'eventhub.content'")->fetch()['TOTAL'])->toBe(24);
            expect(CIBlockElement::Delete($protected))->toBeFalse()
                ->and(CIBlock::Delete($fixture->iblockId))->toBeFalse()
                ->and(CIBlockElement::GetByID($protected)->Fetch())->not->toBeFalse()
                ->and($fixture->value($protected))->toBe('initial')
                ->and(CIBlockElement::Delete($allowed))->toBeTrue();
        } finally {
            $connection->queryExecute("DELETE FROM b_eventhub_content_protection WHERE ELEMENT_ID = $protected");
            $GLOBALS['APPLICATION']->ResetException();
        }
    });
});

it('resumes a partial schema installation without replacing existing rows', function (): void {
    $installer = CModule::CreateModuleObject('eventhub.content');
    $installer->DoInstall();
    $connection = Application::getConnection();
    $backup = 'b_eh_gate_binding_' . bin2hex(random_bytes(6));
    $token = hash('sha256', random_bytes(32));
    $connection->queryExecute("INSERT INTO b_eventhub_content_snapshot (TOKEN_HASH, SCHEMA_VERSION, CREATED_AT, EXPIRES_AT, CHECKSUM, ITEM_COUNT) VALUES ('$token', 1, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), '" . str_repeat('0', 64) . "', 0)");
    $connection->queryExecute("RENAME TABLE b_eventhub_content_organizer_binding TO $backup");
    try {
        $installer->DoInstall();
        $installer->DoInstall();
        expect($connection->isTableExists('b_eventhub_content_organizer_binding'))->toBeTrue()
            ->and((int) $connection->query("SELECT COUNT(*) AS TOTAL FROM b_eventhub_content_snapshot WHERE TOKEN_HASH = '$token'")->fetch()['TOTAL'])->toBe(1)
            ->and((int) $connection->query("SELECT COUNT(*) AS TOTAL FROM b_module_to_module WHERE TO_MODULE_ID = 'eventhub.content'")->fetch()['TOTAL'])->toBe(24);
    } finally {
        if ($connection->isTableExists('b_eventhub_content_organizer_binding')) {
            $connection->dropTable('b_eventhub_content_organizer_binding');
        }
        $connection->queryExecute("RENAME TABLE $backup TO b_eventhub_content_organizer_binding");
        $connection->queryExecute("DELETE FROM b_eventhub_content_snapshot WHERE TOKEN_HASH = '$token'");
        $installer->DoInstall();
    }
});

it('roundtrips the full opaque organizer identity without case folding or rewriting existing bindings', function (): void {
    $connection = Application::getConnection();
    $backup = 'b_eh_gate_binding_' . bin2hex(random_bytes(6));
    $renamed = false;
    $login = 'eh_gate_' . bin2hex(random_bytes(6));
    $password = bin2hex(random_bytes(20)) . 'aA1!';
    $user = new CUser();
    $userId = (int) $user->Add([
        'LOGIN' => $login,
        'EMAIL' => $login . '@example.test',
        'PASSWORD' => $password,
        'CONFIRM_PASSWORD' => $password,
        'ACTIVE' => 'Y',
    ]);
    expect($userId)->toBeGreaterThan(0);
    try {
        $connection->queryExecute("RENAME TABLE b_eventhub_content_organizer_binding TO $backup");
        $renamed = true;
        $connection->queryExecute("CREATE TABLE b_eventhub_content_organizer_binding LIKE $backup");
        $connection->queryExecute('ALTER TABLE b_eventhub_content_organizer_binding MODIFY ORGANIZER_ID CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
        $connection->queryExecute("INSERT INTO b_eventhub_content_organizer_binding (CMS_USER_ID, ORGANIZER_ID, BOUND_AT) VALUES ($userId, 'opaque:preserve-case', UTC_TIMESTAMP())");
        $installer = CModule::CreateModuleObject('eventhub.content');
        $installer->DoInstall();
        expect($connection->query("SELECT ORGANIZER_ID FROM b_eventhub_content_organizer_binding WHERE CMS_USER_ID = $userId")->fetch()['ORGANIZER_ID'])->toBe('opaque:preserve-case');
        $identity = str_repeat("\u{1D400}", 126) . 'Aa';
        $quoted = $connection->getSqlHelper()->forSql($identity);
        $otherCase = $connection->getSqlHelper()->forSql(str_repeat("\u{1D400}", 126) . 'aa');
        $connection->queryExecute("UPDATE b_eventhub_content_organizer_binding SET ORGANIZER_ID = '$quoted' WHERE CMS_USER_ID = $userId");
        $installer->DoInstall();
        expect($connection->query("SELECT ORGANIZER_ID FROM b_eventhub_content_organizer_binding WHERE CMS_USER_ID = $userId")->fetch()['ORGANIZER_ID'])->toBe($identity)
            ->and((int) $connection->query("SELECT COUNT(*) AS TOTAL FROM b_eventhub_content_organizer_binding WHERE CMS_USER_ID = $userId AND ORGANIZER_ID = '$quoted'")->fetch()['TOTAL'])->toBe(1)
            ->and((int) $connection->query("SELECT COUNT(*) AS TOTAL FROM b_eventhub_content_organizer_binding WHERE CMS_USER_ID = $userId AND ORGANIZER_ID = '$otherCase'")->fetch()['TOTAL'])->toBe(0);
    } finally {
        if ($renamed) {
            if ($connection->isTableExists('b_eventhub_content_organizer_binding')) {
                $connection->dropTable('b_eventhub_content_organizer_binding');
            }
            $connection->queryExecute("RENAME TABLE $backup TO b_eventhub_content_organizer_binding");
        }
        if (!CUser::Delete($userId)) {
            throw new RuntimeException('Binding fixture user cleanup failed');
        }
    }
});
