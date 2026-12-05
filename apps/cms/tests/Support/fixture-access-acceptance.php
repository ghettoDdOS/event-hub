<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\UserGroupTable;
use Bitrix\Main\UserTable;
use EventHub\Content\ContentAccess;
use EventHub\Content\ContentState;
use EventHub\Content\Tests\Support\AdminHttp;

const EVENTHUB_ADMIN = '/bitrix/admin/eventhub_content.php';

final class FixtureAccessCheckFailed extends RuntimeException {}

function requireFixtureCheck(bool $condition, string $step): void
{
    if (!$condition) {
        throw new FixtureAccessCheckFailed($step);
    }
}

function fixtureRequest(CurlHandle $browser, string $path, ?array $post = null): string
{
    curl_setopt($browser, CURLOPT_URL, 'https://' . getenv('CMS_HOST') . ':' . getenv('EVENTHUB_ACL_HTTPS_PORT') . $path);
    if ($post !== null) {
        curl_setopt($browser, CURLOPT_POSTFIELDS, http_build_query($post));
    } else {
        curl_setopt($browser, CURLOPT_HTTPGET, true);
    }
    $result = curl_exec($browser);
    $status = curl_getinfo($browser, CURLINFO_RESPONSE_CODE);
    requireFixtureCheck(is_string($result) && $status >= 200 && $status < 400, 'HTTPS request failed: ' . strtok($path, '?'));
    return $result;
}

function fixtureBrowser(?string $role = null): CurlHandle
{
    $browser = curl_init();
    curl_setopt_array($browser, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_TIMEOUT => 8,
        CURLOPT_PROXY => '',
    ]);
    if ($role !== null) {
        $path = '/bitrix/admin/?lang=en';
        fixtureRequest($browser, $path, [
            'AUTH_FORM' => 'Y', 'TYPE' => 'AUTH', 'Login' => 'Y',
            'USER_LOGIN' => 'fixture-' . $role, 'USER_PASSWORD' => getenv('EVENTHUB_FIXTURE_PASSWORD'),
            'sessid' => AdminHttp::csrf(fixtureRequest($browser, $path)),
        ]);
    }
    return $browser;
}

function fixtureRoleId(string $role): int
{
    $login = 'fixture-' . $role;
    $account = UserTable::getRow(['select' => ['ID', 'LOGIN', 'XML_ID', 'ACTIVE'], 'filter' => ['=LOGIN' => $login]]);
    requireFixtureCheck($account !== null && $account['LOGIN'] === $login && $account['XML_ID'] === 'eventhub-' . $login
        && $account['ACTIVE'] === 'Y', 'Fixture account ownership or activity not confirmed: ' . $role);
    $id = (int) $account['ID'];
    requireFixtureCheck($GLOBALS['USER']->Login($login, (string) getenv('EVENTHUB_FIXTURE_PASSWORD')) === true
        && (int) $GLOBALS['USER']->GetID() === $id
        && $GLOBALS['USER']->IsAdmin() === ($role === 'admin')
        && ContentAccess::editor() === in_array($role, ['admin', 'marketer'], true)
        && ContentAccess::organizer() === ($role === 'organizer'), 'Fixture role not confirmed: ' . $role);
    return $id;
}

function fixtureRecords(): array
{
    $events = [];
    $rows = CIBlockElement::GetList(['ID' => 'ASC'], ['IBLOCK_TYPE' => 'eventhub', 'IBLOCK_CODE' => 'events', 'CHECK_PERMISSIONS' => 'N'], false, false, ['ID', 'CODE']);
    while ($row = $rows->Fetch()) {
        $events[$row['CODE']] = ContentState::load((int) $row['ID']);
    }
    return $events;
}

/** @return array{CurlHandle, CurlHandle} */
function checkFixturePages(array $paid, array $free): array
{
    $page = EVENTHUB_ADMIN . '?lang=en';
    $marker = '<main class="eventhub-content-admin">';
    $paidPage = $page . '&event=' . $paid['ID'];
    $freePage = $page . '&event=' . $free['ID'];
    $organizer = fixtureBrowser('organizer');
    $marketer = fixtureBrowser('marketer');
    $own = fixtureRequest($organizer, $paidPage);
    $editor = fixtureRequest($marketer, $paidPage);
    requireFixtureCheck(str_contains($own, 'id="capacity-form"') && str_contains($editor, $marker), 'Fixture role page not available');
    requireFixtureCheck(str_contains(fixtureRequest(fixtureBrowser('admin'), $page), $marker), 'Administrator page not available');
    foreach ([fixtureBrowser(), fixtureBrowser('participant')] as $browser) {
        requireFixtureCheck(!str_contains(fixtureRequest($browser, $page), $marker), 'Anonymous or participant received module access');
    }
    requireFixtureCheck(!str_contains(fixtureRequest($organizer, $page), 'event=' . $free['ID'])
        && str_contains(fixtureRequest($organizer, $freePage), 'The record is unavailable'), 'Unassigned event visible');
    $organizerToken = AdminHttp::csrf($own);
    $marketerToken = AdminHttp::csrf($editor);
    foreach ([[$freePage, $free['ID'], $organizerToken], [$paidPage, $paid['ID'], null], [$paidPage, $paid['ID'], $marketerToken]] as [$url, $id, $token]) {
        $post = ['action' => 'change', 'event' => $id, 'capacity' => '12345'];
        if ($token !== null) {
            $post['sessid'] = $token;
        }
        requireFixtureCheck(str_contains(fixtureRequest($organizer, $url, $post), 'Changes were not saved'), 'Invalid organizer write not rejected');
    }
    $query = '?lang=en&type=eventhub&IBLOCK_ID=' . $paid['IBLOCK_ID'];
    $edit = '/bitrix/admin/iblock_element_edit.php' . $query . '&ID=' . $paid['ID'];
    $list = '/bitrix/admin/iblock_element_admin.php' . $query;
    foreach ([[$marketer, $marketerToken], [$organizer, $organizerToken]] as [$browser, $token]) {
        foreach (['/bitrix/admin/index.php', '/bitrix/admin/user_admin.php', '/bitrix/admin/settings.php', '/bitrix/admin/module_admin.php', $edit, $list] as $path) {
            $body = fixtureRequest($browser, $path);
            requireFixtureCheck(str_contains($body, 'Access denied') || AdminHttp::input($body, 'USER_LOGIN') !== null, 'Native route not denied');
        }
        foreach ([[$edit, ['Update' => 'Y', 'apply' => 'Y', 'NAME' => 'Must not save']], [$list, ['action' => 'delete', 'ID' => [$paid['ID']]]]] as [$url, $post]) {
            $body = fixtureRequest($browser, $url, $post + ['sessid' => $token]);
            requireFixtureCheck(str_contains($body, 'Access denied') || AdminHttp::input($body, 'USER_LOGIN') !== null, 'Native write not denied');
        }
    }
    return [$marketer, $organizer];
}

function checkFixtureAccess(): void
{
    $app = $GLOBALS['APPLICATION'];
    $acl = '/var/www/html/bitrix/admin/.access.php';
    $journal = '/var/lib/eventhub-cms/fixture-acl-check';
    $before = fixtureRecords();
    requireFixtureCheck(isset($before['eh-demo-paid'], $before['eh-demo-free']), 'Demo records not found');
    $users = [];
    $codes = ['marketer' => 'eh_fixture_acl_marketer', 'organizer' => 'eh_fixture_acl_organizer'];
    $marker = '<main class="eventhub-content-admin">';
    fixtureRoleId('admin');
    fixtureRoleId('participant');
    foreach ($codes as $role => $code) {
        $users[$role] = fixtureRoleId($role);
        requireFixtureCheck(!CGroup::GetIDByCode($code), 'Pending fixture ACL group: ' . $role);
        requireFixtureCheck(!str_contains(fixtureRequest(fixtureBrowser($role), EVENTHUB_ADMIN . '?lang=en'), $marker), 'Fixture already has native page access');
    }
    requireFixtureCheck($users['marketer'] !== $users['organizer'] && !file_exists($acl) && !is_link($acl), 'Existing administrator ACL; use an isolated clean setup');
    requireFixtureCheck($GLOBALS['USER']->Login((string) getenv('CMS_ADMIN_LOGIN'), (string) getenv('CMS_ADMIN_PASSWORD')) === true
        && $GLOBALS['USER']->IsAdmin(), 'CMS administrator required');
    umask(0077);
    requireFixtureCheck(@mkdir($journal, 0700), 'Pending fixture ACL journal; inspect the isolated runtime');
    $groups = [];
    $expected = [];
    $aclWritten = false;
    try {
        foreach ($codes as $role => $code) {
            $group = (int) (new CGroup())->Add(['NAME' => $code, 'STRING_ID' => $code, 'ACTIVE' => 'Y']);
            requireFixtureCheck($group > 2, 'Temporary fixture group not created: ' . $role);
            $groups[$role] = $group;
            requireFixtureCheck(CUser::AppendUserGroup($users[$role], [[
                'GROUP_ID' => $group, 'DATE_ACTIVE_TO' => ConvertTimeStamp(time() + 600, 'FULL'),
            ]]) !== false, 'Temporary membership not created: ' . $role);
            $expected['G' . $group] = 'R';
        }
        requireFixtureCheck(!file_exists($acl) && !is_link($acl), 'Administrator ACL changed before the grant');
        $aclWritten = true;
        $app->SetFileAccessPermission(EVENTHUB_ADMIN, $expected);
        foreach (array_keys($expected) as $group) {
            requireFixtureCheck(in_array('fm_view_file', CUser::GetFileOperations([SITE_ID, EVENTHUB_ADMIN], [$group]), true)
                && $app->GetFileAccessPermission('/bitrix/admin/', [$group]) === 'D'
                && $app->GetFileAccessPermission('/bitrix/admin/iblock_element_edit.php', [$group]) === 'D', 'Unexpected effective ACL');
        }
        $browsers = checkFixturePages($before['eh-demo-paid'], $before['eh-demo-free']);
        requireFixtureCheck(fixtureRecords() == $before, 'Demo records changed during the negative checks');
    } finally {
        if ($aclWritten && (file_exists($acl) || is_link($acl))) {
            $PERM = [];
            requireFixtureCheck(!is_link($acl), 'ACL changed unexpectedly; fixture ACL journal retained');
            require $acl;
            requireFixtureCheck($PERM === ['eventhub_content.php' => $expected] && unlink($acl), 'ACL changed unexpectedly; fixture ACL journal retained');
            opcache_invalidate($acl, true);
            $GLOBALS['CACHE_MANAGER']->CleanDir('menu');
            CBitrixComponent::clearComponentCache('bitrix:menu');
        }
        foreach ($groups as $role => $group) {
            $members = UserGroupTable::getList(['select' => ['USER_ID'], 'filter' => ['=GROUP_ID' => $group]])->fetchAll();
            requireFixtureCheck(($members === [] || array_map('intval', array_column($members, 'USER_ID')) === [$users[$role]])
                && (int) CGroup::GetIDByCode($codes[$role]) === $group && CGroup::Delete($group), 'Temporary group changed unexpectedly; fixture ACL journal retained');
        }
        requireFixtureCheck(rmdir($journal), 'Fixture ACL journal could not be removed');
    }
    foreach ($browsers as $browser) {
        requireFixtureCheck(!str_contains(fixtureRequest($browser, EVENTHUB_ADMIN . '?lang=en'), $marker), 'Fixture retains native access after cleanup');
    }
}

if (PHP_SAPI !== 'cli' || !preg_match('/^cms\.[a-z0-9.-]+\.test$/D', (string) getenv('CMS_HOST'))
    || !preg_match('/^[0-9]{2,5}$/D', (string) getenv('EVENTHUB_ACL_HTTPS_PORT'))
    || !str_ends_with((string) getenv('CMS_DB_NAME'), '_test')) {
    exit(2);
}
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'Fixture CMS access check failed: ' . ($error instanceof FixtureAccessCheckFailed ? $error->getMessage() : $error::class) . PHP_EOL);
    exit(1);
});
$_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = getenv('CMS_HOST');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
require '/var/www/html/bitrix/modules/main/include/prolog_before.php';
require '/app/tests/Support/AdminHttp.php';
requireFixtureCheck(str_ends_with(Application::getConnection()->getDatabase(), '_test'), 'Database is not an isolated fixture database');
requireFixtureCheck(Loader::includeModule('iblock') && Loader::includeModule('eventhub.content'), 'Content modules not available');
checkFixtureAccess();
echo "PASS fixture-only HTTPS access, negative checks and cleanup\n";
