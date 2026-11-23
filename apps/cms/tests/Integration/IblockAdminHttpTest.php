<?php

declare(strict_types=1);

use Bitrix\Main\EventManager;
use EventHub\Content\Tests\Support\AdminFileAccess;
use EventHub\Content\Tests\Support\AdminHttp;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\IblockFixture;
use EventHub\Content\Tests\Support\IblockHttpGuard;

beforeAll(fn() => Cms::boot());

it('restores the exact administrator ACL when a test request fails', function (): void {
    $path = '/var/www/html/bitrix/.access.php';
    $original = hash_file('sha256', $path);
    $group = new CGroup();
    $groupId = (int) $group->Add(['NAME' => 'Compatibility ACL cleanup', 'ACTIVE' => 'Y']);
    try {
        expect($groupId)->toBeGreaterThan(2);
        expect(fn() => AdminFileAccess::run($groupId, static function (): void {
            throw new DomainException('Compatibility request failed');
        }))->toThrow(DomainException::class, 'Compatibility request failed');
        expect(hash_file('sha256', $path))->toBe($original)
            ->and($GLOBALS['APPLICATION']->GetFileAccessPermission('/bitrix/admin/', ['G' . $groupId]))->toBe('D');
    } finally {
        if ($groupId && !CGroup::Delete($groupId)) {
            throw new RuntimeException('Compatibility ACL group cleanup failed');
        }
    }
});

it('enforces native write permissions on real admin forms and bulk actions', function (string $permission): void {
    IblockFixture::run(function (IblockFixture $fixture) use ($permission): void {
        $group = new CGroup();
        $groupId = (int) $group->Add(['NAME' => 'Compatibility HTTP group', 'ACTIVE' => 'Y']);
        $login = 'eh_gate_' . bin2hex(random_bytes(6));
        $password = bin2hex(random_bytes(20)) . 'aA1!';
        $user = new CUser();
        $userId = 0;
        try {
            expect($groupId)->toBeGreaterThan(0);
            $userId = (int) $user->Add([
                'LOGIN' => $login,
                'EMAIL' => $login . '@example.test',
                'PASSWORD' => $password,
                'CONFIRM_PASSWORD' => $password,
                'ACTIVE' => 'Y',
                'GROUP_ID' => [$groupId],
            ]);
            expect($userId)->toBeGreaterThan(0);
            CIBlock::SetPermission($fixture->iblockId, [1 => 'X', 2 => 'D', $groupId => $permission]);
            $id = $fixture->element();
            $edit = '/bitrix/admin/' . CIBlock::GetAdminElementEditLink($fixture->iblockId, $id);
            $list = '/bitrix/admin/' . CIBlock::GetAdminElementListLink($fixture->iblockId);
            AdminFileAccess::run($groupId, function () use ($login, $password, $edit, $list, $fixture, $id, $permission): void {
                $http = new AdminHttp();
                $http->login($login, $password);
                $csrf = AdminHttp::csrf($http->request('/bitrix/admin/'));
                $page = $http->request($edit);
                if ($permission === 'W') {
                    expect(AdminHttp::input($page, 'NAME'))->toBe('Original');
                } else {
                    expect(AdminHttp::input($page, 'NAME'))->toBeNull();
                }
                $http->request($edit, [
                    'Update' => 'Y', 'apply' => 'Y', 'sessid' => $csrf,
                    'NAME' => 'HTTP saved', 'ACTIVE' => 'Y',
                    'PROP' => [$fixture->propertyId => ['n0' => 'HTTP property']],
                ]);
                expect(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe($permission === 'W' ? 'HTTP saved' : 'Original')
                    ->and($fixture->value($id))->toBe($permission === 'W' ? 'HTTP property' : 'initial');
                $http->request($list, [
                    'sessid' => $csrf, 'action' => 'deactivate', 'ID' => [$id],
                ]);
                expect(CIBlockElement::GetByID($id)->Fetch()['ACTIVE'])->toBe($permission === 'W' ? 'N' : 'Y');
            });
        } finally {
            if ($userId && !CUser::Delete($userId)) {
                throw new RuntimeException('Compatibility HTTP user cleanup failed');
            }
            if ($groupId && !CGroup::Delete($groupId)) {
                throw new RuntimeException('Compatibility HTTP group cleanup failed');
            }
        }
    });
})->with(['W', 'R', 'D']);

it('honors update and delete vetoes in real admin HTTP requests', function (): void {
    IblockFixture::run(function (IblockFixture $fixture): void {
        $allowed = $fixture->element('Allowed');
        $protected = $fixture->element('Protected');
        $events = ['OnBeforeIBlockElementUpdate' => 'update', 'OnBeforeIBlockElementDelete' => 'delete'];
        // Only the test DB registers this test-only file; no runtime code is copied into read-only local.
        $path = '/../../../../app/tests/Support/IblockHttpGuard.php';
        $manager = EventManager::getInstance();
        try {
            foreach ($events as $event => $method) {
                $manager->registerEventHandlerCompatible(
                    'iblock',
                    $event,
                    'main',
                    IblockHttpGuard::class,
                    $method,
                    100,
                    $path,
                    [$protected],
                );
            }
            $http = new AdminHttp();
            $http->login(getenv('CMS_ADMIN_LOGIN'), getenv('CMS_ADMIN_PASSWORD'));
            $edit = '/bitrix/admin/' . CIBlock::GetAdminElementEditLink($fixture->iblockId, $protected);
            $list = '/bitrix/admin/' . CIBlock::GetAdminElementListLink($fixture->iblockId);
            $csrf = AdminHttp::csrf($http->request($edit));
            $page = $http->request($edit, [
                'Update' => 'Y', 'apply' => 'Y', 'sessid' => $csrf,
                'NAME' => 'Denied', 'ACTIVE' => 'Y',
                'PROP' => [$fixture->propertyId => ['n0' => 'denied']],
            ]);
            expect(CIBlockElement::GetByID($protected)->Fetch()['NAME'])->toBe('Protected')
                ->and($fixture->value($protected))->toBe('initial')
                ->and(str_contains($page, 'Compatibility HTTP update denied'))->toBeTrue();
            $http->request($list, [
                'sessid' => $csrf, 'action' => 'deactivate', 'ID' => [$allowed, $protected],
            ]);
            expect(CIBlockElement::GetByID($allowed)->Fetch()['ACTIVE'])->toBe('N')
                ->and(CIBlockElement::GetByID($protected)->Fetch()['ACTIVE'])->toBe('Y');
            $http->request($list, [
                'sessid' => $csrf, 'action' => 'delete', 'ID' => [$allowed, $protected],
            ]);
            expect(CIBlockElement::GetByID($allowed)->Fetch())->toBeFalse()
                ->and(CIBlockElement::GetByID($protected)->Fetch()['NAME'])->toBe('Protected')
                ->and($fixture->value($protected))->toBe('initial');
        } finally {
            foreach ($events as $event => $method) {
                $manager->unRegisterEventHandler('iblock', $event, 'main', IblockHttpGuard::class, $method, $path, [$protected]);
            }
        }
    });
});
