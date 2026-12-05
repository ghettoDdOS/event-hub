<?php

declare(strict_types=1);

use Bitrix\Main\UserTable;
use EventHub\Content\ContentAccess;
use EventHub\Content\ContentState;
use EventHub\Content\OrganizerBindings;
use EventHub\Content\ServiceProblem;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\ContentUsers;
use EventHub\Content\Tests\Support\DirectoryHttp;
use EventHub\Content\Tests\Support\Runtime;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('assigns the paid demo at bootstrap and preserves editor changes and revocations on replay', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $roles = ['admin', 'marketer', 'organizer', 'participant'];
        $account = static fn(string $role): ?array => UserTable::getRow([
            'select' => ['ID', 'XML_ID'],
            'filter' => ['=LOGIN' => 'fixture-' . $role],
        ]);
        foreach ($roles as $role) {
            expect($account($role))->toBeNull();
        }
        $password = bin2hex(random_bytes(24));
        $organizer = 'c5192952-14de-4c10-852e-a960b52252fc';
        $directory = new DirectoryHttp();
        $flags = ['EVENTHUB_INSTALL_FIXTURES' => 'yes', 'CMS_ALLOW_DEMO_CONTENT' => 'yes'];
        $previous = [];
        try {
            foreach ($flags as $name => $value) {
                $previous[$name] = getenv($name);
                putenv($name . '=' . $value);
            }
            $seed = static fn(): array => Runtime::run('/app/bootstrap/fixtures.php', [], ['EVENTHUB_FIXTURE_PASSWORD' => $password]);
            expect($seed()['code'])->toBe(0);
            $identities = array_map($account, $roles);
            $user = (int) $account('organizer')['ID'];
            expect(OrganizerBindings::get($user))->toBeNull();

            require_once '/app/local/php_interface/demo/ContentDemo20261120000003.php';
            $demo = new Sprint\Migration\ContentDemo20261120000003();
            $block = ContentMigrationFixture::blocks()['events'];
            $directory->state(['status' => 503]);
            expect(fn() => $demo->up())->toThrow(ServiceProblem::class)
                ->and(OrganizerBindings::get($user))->toBeNull()
                ->and((int) CIBlockElement::GetList([], ['IBLOCK_ID' => $block, 'CHECK_PERMISSIONS' => 'N'], [], false))->toBe(0);

            $directory->state(['items' => [['id' => $organizer, 'displayName' => 'Fixture Organizer']]]);
            $demo->up();
            $event = static fn(string $code): array => CIBlockElement::GetList(
                [],
                ['IBLOCK_ID' => $block, '=CODE' => $code, 'CHECK_PERMISSIONS' => 'N'],
                false,
                false,
                ['ID', 'XML_ID'],
            )->Fetch();
            $paid = $event('eh-demo-paid');
            $free = $event('eh-demo-free');
            $paidId = (int) $paid['ID'];
            $freeId = (int) $free['ID'];
            expect(OrganizerBindings::get($user))->toBe($organizer)
                ->and(ContentState::load($paidId)['PROPERTIES']['ORGANIZERS'])->toBe([$organizer])
                ->and(ContentState::load($freeId)['PROPERTIES']['ORGANIZERS'])->toBe([]);
            $users = new ContentUsers();
            $users->as(['login' => 'fixture-organizer', 'password' => $password], function () use ($paidId, $freeId): void {
                expect((int) ContentAccess::assignedEvent($paidId)['ID'])->toBe($paidId)
                    ->and(fn() => ContentAccess::assignedEvent($freeId))->toThrow(DomainException::class, 'Current event assignment is required');
            });
            $users->as(['login' => 'fixture-marketer', 'password' => $password], function () use ($paidId, $block): void {
                CIBlockElement::SetPropertyValuesEx($paidId, $block, ['DESCRIPTION_EN' => ContentFixture::html('<p>Editor kept this.</p>')]);
                CIBlockElement::SetPropertyValuesEx($paidId, $block, ['ORGANIZERS' => false]);
            });
            OrganizerBindings::unbind($user);
            $directory->state(['status' => 503]);
            expect($seed()['code'])->toBe(0);
            $demo->up();
            expect($event('eh-demo-paid'))->toBe($paid)
                ->and($event('eh-demo-free'))->toBe($free)
                ->and((int) CIBlockElement::GetList([], ['IBLOCK_ID' => $block, 'CHECK_PERMISSIONS' => 'N'], [], false))->toBe(6)
                ->and(array_map($account, $roles))->toBe($identities)
                ->and(OrganizerBindings::get($user))->toBeNull()
                ->and(ContentState::load($paidId)['PROPERTIES']['ORGANIZERS'])->toBe([])
                ->and(ContentState::load($paidId)['PROPERTIES']['DESCRIPTION_EN'])->toBe('<p>Editor kept this.</p>');
        } finally {
            ContentUsers::administrator();
            foreach ($roles as $role) {
                $row = $account($role);
                if ($row !== null && $row['XML_ID'] === 'eventhub-fixture-' . $role) {
                    if ($role === 'organizer' && OrganizerBindings::get((int) $row['ID']) !== null) {
                        OrganizerBindings::unbind((int) $row['ID']);
                    }
                    expect(CUser::Delete((int) $row['ID']))->toBeTrue();
                }
            }
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
            $directory->close();
        }
    });
});
