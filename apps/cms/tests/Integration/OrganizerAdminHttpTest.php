<?php

declare(strict_types=1);

use EventHub\Content\ContentState;
use EventHub\Content\OrganizerBindings;
use EventHub\Content\Tests\Support\AdminFileAccess;
use EventHub\Content\Tests\Support\AdminHttp;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\ContentUsers;
use EventHub\Content\Tests\Support\DirectoryHttp;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('uses native admin sessions for search and multi selection and reserves account binding to administrators with CSRF', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $users = new ContentUsers();
        $directory = new DirectoryHttp();
        try {
            $marketer = $users->account('marketer');
            $organizer = $users->account('organizer');
            $directory->state(['items' => [
                ['id' => 'opaque-A', 'displayName' => 'Organizer <A>'],
                ['id' => 'opaque-Б', 'displayName' => 'Organizer B'],
            ]]);
            $directory->adminRequests(function () use ($directory, $f, $marketer, $organizer): void {
                AdminFileAccess::run($marketer['group'], function () use ($directory, $f, $marketer, $organizer): void {
                    $http = new AdminHttp();
                    $http->login($marketer['login'], $marketer['password']);
                    $path = '/bitrix/admin/eventhub_content.php?event=' . $f['event'] . '&lang=en';
                    $page = $http->request($path . '&q=Organizer');
                    expect(str_contains($page, 'Organizer &lt;A&gt;'))->toBeTrue()
                        ->and(str_contains($page, 'name="selected[]"'))->toBeTrue();
                    $csrf = AdminHttp::csrf($page);
                    $http->request($path, ['action' => 'assign', 'event' => $f['event'], 'selected' => ['opaque-A', 'opaque-Б'], 'sessid' => $csrf]);
                    expect(ContentState::load($f['event'])['PROPERTIES']['ORGANIZERS'])->toBe(['opaque-A', 'opaque-Б']);
                    $native = $http->request('/bitrix/admin/' . CIBlock::GetAdminElementEditLink($f['blocks']['events'], $f['event']));
                    expect(str_contains($native, 'data-eventhub-organizers'))->toBeTrue()
                        ->and(str_contains($native, 'eventhub_content.php?event=' . $f['event']))->toBeTrue();
                    foreach ([
                        ['action' => 'assign', 'event' => $f['event'], 'selected' => []],
                        ['action' => 'assign', 'event' => $f['event'], 'selected' => ['unknown'], 'sessid' => $csrf],
                        ['action' => 'assign', 'event' => $f['event'], 'selected' => [], 'PRICE_KOPECKS' => '0', 'sessid' => $csrf],
                        ['action' => 'bind', 'user' => $organizer['id'], 'organizer' => 'opaque-A', 'sessid' => $csrf],
                    ] as $post) {
                        $http->request($path, $post);
                        expect(ContentState::load($f['event'])['PROPERTIES']['ORGANIZERS'])->toBe(['opaque-A', 'opaque-Б'])
                            ->and(OrganizerBindings::get($organizer['id']))->toBeNull();
                    }
                    $directory->state(['status' => 503]);
                    $http->request($path, ['action' => 'assign', 'event' => $f['event'], 'selected' => ['opaque-A'], 'sessid' => $csrf]);
                    expect(ContentState::load($f['event'])['PROPERTIES']['ORGANIZERS'])->toBe(['opaque-A', 'opaque-Б']);
                    $directory->state(['items' => [['id' => 'opaque-A', 'displayName' => 'A']]]);
                    $admin = new AdminHttp();
                    $admin->login(getenv('CMS_ADMIN_LOGIN'), getenv('CMS_ADMIN_PASSWORD'));
                    $binding = '/bitrix/admin/eventhub_content.php?account=' . $organizer['id'] . '&lang=en&q=A';
                    $csrf = AdminHttp::csrf($admin->request($binding));
                    $groups = CUser::GetUserGroup($organizer['id']);
                    $admin->request($binding, ['action' => 'bind', 'user' => $organizer['id'], 'organizer' => 'opaque-A', 'sessid' => $csrf]);
                    expect(OrganizerBindings::get($organizer['id']))->toBe('opaque-A')
                        ->and(CUser::GetUserGroup($organizer['id']))->toBe($groups);
                    $directory->state(['items' => []]);
                    $admin->request($binding, ['action' => 'bind', 'user' => $organizer['id'], 'organizer' => 'revoked', 'sessid' => $csrf]);
                    expect(OrganizerBindings::get($organizer['id']))->toBe('opaque-A');
                    $admin->request($binding, ['action' => 'unbind', 'user' => $organizer['id'], 'sessid' => $csrf]);
                    expect(OrganizerBindings::get($organizer['id']))->toBeNull();
                    $directory->state(['status' => 503]);
                    $token = AdminHttp::csrf($http->request($path));
                    $http->request($path, ['action' => 'assign', 'event' => $f['event'], 'sessid' => $token]);
                    expect(ContentState::load($f['event'])['PROPERTIES']['ORGANIZERS'])->toBe([]);
                });
            });
        } finally {
            $directory->close();
            $users->close();
        }
    });
});

it('enforces assigned organizer HTTP fields, native bulk denial, current revocation and fail closed outage without blocking admin edits', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $users = new ContentUsers();
        $directory = new DirectoryHttp();
        try {
            $own = $users->account('organizer');
            $foreign = $users->account('organizer');
            $guest = $users->account('guest');
            OrganizerBindings::bind($own['id'], 'opaque-A');
            CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ['opaque-A']]);
            expect((new CIBlockElement())->Update($f['event'], ['ACTIVE' => 'Y']))->toBeTrue();
            $directory->adminRequests(function () use ($f, $own, $foreign, $guest, $directory): void {
                AdminFileAccess::run($own['group'], function () use ($f, $own, $foreign, $guest, $directory): void {
                    $path = '/bitrix/admin/eventhub_content.php?event=' . $f['event'] . '&lang=en';
                    $http = new AdminHttp();
                    $http->login($own['login'], $own['password']);
                    $page = $http->request($path);
                    expect(AdminHttp::input($page, 'capacity'))->toBe('10')
                        ->and(AdminHttp::input($page, 'NAME'))->toBeNull();
                    $csrf = AdminHttp::csrf($page);
                    $http->request($path, ['action' => 'change', 'event' => $f['event'], 'capacity' => '15', 'sessid' => $csrf]);
                    expect(ContentFixture::value($f['blocks']['events'], $f['event'], 'SEAT_CAPACITY'))->toBe('15');
                    foreach ([
                        ['capacity' => '17'],
                        ['capacity' => '17', 'price' => '0', 'sessid' => $csrf],
                        ['hide' => 'N', 'sessid' => $csrf],
                        ['ACTIVE' => 'Y', 'sessid' => $csrf],
                        ['event' => [$f['event']], 'capacity' => '17', 'sessid' => $csrf],
                    ] as $post) {
                        $http->request($path, $post + ['action' => 'change', 'event' => $f['event']]);
                        expect(ContentFixture::value($f['blocks']['events'], $f['event'], 'SEAT_CAPACITY'))->toBe('15');
                    }
                    $list = '/bitrix/admin/' . CIBlock::GetAdminElementListLink($f['blocks']['events']);
                    $http->request($list, ['action' => 'deactivate', 'ID' => [$f['event']], 'sessid' => $csrf]);
                    expect(CIBlockElement::GetByID($f['event'])->Fetch()['ACTIVE'])->toBe('Y');
                    foreach ([$foreign, $guest] as $account) {
                        $client = new AdminHttp();
                        $client->login($account['login'], $account['password']);
                        $token = AdminHttp::csrf($client->request('/bitrix/admin/'));
                        $client->request($path, ['action' => 'change', 'event' => $f['event'], 'capacity' => '20', 'sessid' => $token]);
                        expect(ContentFixture::value($f['blocks']['events'], $f['event'], 'SEAT_CAPACITY'))->toBe('15');
                    }
                    $directory->state(['items' => []]);
                    $http->request($path, ['action' => 'change', 'event' => $f['event'], 'hide' => 'Y', 'sessid' => $csrf]);
                    expect(CIBlockElement::GetByID($f['event'])->Fetch()['ACTIVE'])->toBe('Y');
                    $directory->state(['status' => 503]);
                    $http->request($path, ['action' => 'change', 'event' => $f['event'], 'hide' => 'Y', 'sessid' => $csrf]);
                    expect(CIBlockElement::GetByID($f['event'])->Fetch()['ACTIVE'])->toBe('Y')
                        ->and((new CIBlockElement())->Update($f['event'], ['NAME' => 'Admin during outage']))->toBeTrue();
                    $directory->state(['items' => [['id' => 'opaque-A', 'displayName' => 'A']]]);
                    $http->request($path, ['action' => 'change', 'event' => $f['event'], 'hide' => 'Y', 'sessid' => $csrf]);
                    expect(CIBlockElement::GetByID($f['event'])->Fetch()['ACTIVE'])->toBe('N');
                    $admin = new AdminHttp();
                    $admin->login(getenv('CMS_ADMIN_LOGIN'), getenv('CMS_ADMIN_PASSWORD'));
                    $token = AdminHttp::csrf($admin->request($path));
                    $admin->request($path, ['action' => 'assign', 'event' => $f['event'], 'sessid' => $token]);
                    $http->request($path, ['action' => 'change', 'event' => $f['event'], 'capacity' => '25', 'sessid' => $csrf]);
                    expect(ContentFixture::value($f['blocks']['events'], $f['event'], 'SEAT_CAPACITY'))->toBe('15')
                        ->and(ContentState::load($f['event'])['PROPERTIES']['ORGANIZERS'])->toBe([]);
                });
            });
        } finally {
            $directory->close();
            $users->close();
        }
    });
});

it('lists only exact opaque assignments before pagination despite case insensitive native property storage', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        $users = new ContentUsers();
        $directory = new DirectoryHttp();
        try {
            $own = $users->account('organizer');
            $foreign = $users->account('organizer');
            $directory->state(['items' => [
                ['id' => "opaque-'A", 'displayName' => 'Exact A'],
                ['id' => "opaque-'a", 'displayName' => 'Exact a'],
            ]]);
            OrganizerBindings::bind($own['id'], "opaque-'A");
            OrganizerBindings::bind($foreign['id'], "opaque-'a");
            expect((new CIBlockElement())->Update($f['event'], ['NAME' => 'Exact assignment event']))->toBeTrue();
            CIBlockElement::SetPropertyValuesEx($f['event'], $f['blocks']['events'], ['ORGANIZERS' => ["opaque-'A"]]);
            for ($index = 0; $index < 22; ++$index) {
                expect((int) (new CIBlockElement())->Add([
                    'IBLOCK_ID' => $f['blocks']['events'], 'ACTIVE' => 'N',
                    'NAME' => 'Case collision event ' . sprintf('%02d', $index),
                    'PROPERTY_VALUES' => ['ORGANIZERS' => ["opaque-'a"]],
                ]))->toBeGreaterThan(0);
            }
            $directory->adminRequests(function () use ($f, $own, $foreign): void {
                AdminFileAccess::run($own['group'], function () use ($f, $own, $foreign): void {
                    $path = '/bitrix/admin/eventhub_content.php?lang=en';
                    $client = new AdminHttp();
                    $client->login($own['login'], $own['password']);
                    $page = $client->request($path);
                    expect(str_contains($page, 'Exact assignment event'))->toBeTrue()
                        ->and(str_contains($page, 'Case collision event'))->toBeFalse()
                        ->and(str_contains($page, 'page=2'))->toBeFalse();
                    $page = $client->request($path . '&page=2');
                    expect(str_contains($page, 'Case collision event'))->toBeFalse();
                    $client = new AdminHttp();
                    $client->login($foreign['login'], $foreign['password']);
                    $page = $client->request($path);
                    expect(str_contains($page, 'Exact assignment event'))->toBeFalse()
                        ->and(str_contains($page, 'Case collision event 00'))->toBeTrue()
                        ->and(str_contains($page, 'Case collision event 20'))->toBeFalse()
                        ->and(str_contains($page, 'page=2'))->toBeTrue();
                    $page = $client->request($path . '&page=2');
                    expect(str_contains($page, 'Exact assignment event'))->toBeFalse()
                        ->and(str_contains($page, 'Case collision event 00'))->toBeFalse()
                        ->and(str_contains($page, 'Case collision event 20'))->toBeTrue()
                        ->and(str_contains($page, 'Case collision event 21'))->toBeTrue()
                        ->and(str_contains($page, 'page=3'))->toBeFalse();
                    $page = $client->request($path . '&event=' . $f['event']);
                    expect(AdminHttp::input($page, 'capacity'))->toBeNull();
                });
            });
        } finally {
            $directory->close();
            $users->close();
        }
    });
});
