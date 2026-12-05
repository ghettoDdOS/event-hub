<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
$_SERVER['HTTP_HOST'] = getenv('CMS_HOST');
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/bitrix/admin/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
require '/var/www/html/bitrix/modules/main/include/prolog_before.php';

if ($GLOBALS['USER']->Login((string) getenv('CMS_ADMIN_LOGIN'), (string) getenv('CMS_ADMIN_PASSWORD')) !== true
    || !$GLOBALS['USER']->IsAdmin()) {
    throw new RuntimeException('CMS fixtures require an administrator CLI session');
}

$password = getenv('EVENTHUB_FIXTURE_PASSWORD');
if ($password === false || strlen($password) < 16) {
    throw new RuntimeException('EVENTHUB_FIXTURE_PASSWORD must contain at least 16 characters');
}

$roles = [
    'admin' => ['login' => 'fixture-admin', 'email' => 'fixture-admin@example.test', 'group' => null],
    'marketer' => ['login' => 'fixture-marketer', 'email' => 'fixture-marketer@example.test', 'group' => 'eventhub_content_marketer'],
    'organizer' => ['login' => 'fixture-organizer', 'email' => 'fixture-organizer@example.test', 'group' => 'eventhub_content_organizer'],
    'participant' => ['login' => 'fixture-participant', 'email' => 'fixture-participant@example.test', 'group' => null],
];

foreach ($roles as $role => $fixture) {
    $externalId = 'eventhub-fixture-' . $role;
    $existing = \Bitrix\Main\UserTable::getList([
        'filter' => ['=LOGIN' => $fixture['login']],
        'select' => ['XML_ID'],
    ])->fetch();
    if ($existing !== false) {
        if ($existing['XML_ID'] !== $externalId) {
            throw new RuntimeException('CMS fixture account conflict: ' . $role);
        }
        continue;
    }

    $groups = [];
    if ($fixture['group'] !== null) {
        $groupId = (int) \CGroup::GetIDByCode($fixture['group']);
        if ($groupId <= 0) {
            throw new RuntimeException('Missing CMS fixture group: ' . $fixture['group']);
        }
        $groups[] = $groupId;
    }
    if ($role === 'admin') {
        $groups[] = 1;
    }

    $id = (int) (new \CUser())->Add([
        'LOGIN' => $fixture['login'],
        'EMAIL' => $fixture['email'],
        'XML_ID' => $externalId,
        'NAME' => 'EventHub ' . ucfirst($role),
        'ACTIVE' => 'Y',
        'PASSWORD' => $password,
        'CONFIRM_PASSWORD' => $password,
        'GROUP_ID' => $groups,
    ]);
    if ($id <= 0) {
        throw new RuntimeException('Could not create CMS fixture account: ' . $role);
    }
}

echo "CMS fixture accounts ready\n";
