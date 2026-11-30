<?php

declare(strict_types=1);

use Bitrix\Main\Loader;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;

$operation = $argv[1] ?? '';
$code = 'eh-web-acceptance';
$documentRoot = '/var/www/html';
if (PHP_SAPI !== 'cli'
    || getenv('CMS_HOST') !== 'cms.example.test'
    || getenv('EVENTHUB_CATALOG_ACCEPTANCE') !== 'yes'
    || !in_array($operation, ['seed', 'event', 'city', 'topic', 'speaker', 'venue', 'reschedule', 'withdraw', 'recover'], true)) {
    exit(2);
}
$_SERVER['DOCUMENT_ROOT'] = $documentRoot;
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'cms.example.test';
$_SERVER['REQUEST_URI'] = '/bitrix/admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
require $documentRoot . '/bitrix/modules/main/include/prolog_before.php';
require_once __DIR__ . '/ContentMigrationFixture.php';
require_once __DIR__ . '/ContentFixture.php';
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'CMS acceptance save failed (' . $error::class . ")\n");
    exit(1);
});

if ($GLOBALS['USER']->Login(getenv('CMS_ADMIN_LOGIN'), getenv('CMS_ADMIN_PASSWORD')) !== true
    || !$GLOBALS['USER']->IsAdmin() || !Loader::includeModule('iblock')) {
    exit(2);
}

$blocks = ContentMigrationFixture::blocks();
$element = new CIBlockElement();
$lookup = static function (string $kind) use ($blocks, $code): ?array {
    return CIBlockElement::GetList([], [
        'IBLOCK_ID' => $blocks[$kind], '=CODE' => $code . '-' . $kind,
    ], false, false, ['ID', 'XML_ID'])->Fetch() ?: null;
};
$related = ['cities' => 'city', 'topics' => 'topic', 'speakers' => 'speaker', 'venues' => 'venue'];
$save = static function (bool $ok) use ($element): void {
    if (!$ok) {
        throw new RuntimeException('CMS save failed: ' . $element->LAST_ERROR);
    }
};
if ($operation === 'seed') {
    if ((int) CIBlockElement::GetList([], ['IBLOCK_ID' => array_values($blocks)], [], false) !== 0) {
        throw new RuntimeException('Seed requires a fresh empty catalog');
    }
    $f = ContentFixture::graph();
    foreach (['cities' => 'city', 'topics' => 'topic', 'speakers' => 'speaker', 'venues' => 'venue', 'events' => 'event'] as $kind => $key) {
        $save($element->Update($f[$key], ['CODE' => $code . '-' . $kind]));
    }
    $save($element->Update($f['event'], ['ACTIVE' => 'Y']));
} elseif (in_array($operation, $related, true)) {
    $kind = array_search($operation, $related, true);
    $row = $lookup($kind) ?? throw new RuntimeException('Acceptance record not found');
    $save($element->Update((int) $row['ID'], ['NAME' => "Приёмка $operation RU"]));
    CIBlockElement::SetPropertyValuesEx((int) $row['ID'], $blocks[$kind], ['NAME_EN' => "Acceptance $operation EN"]);
} else {
    $row = $lookup('events') ?? throw new RuntimeException('Acceptance event not found');
    $id = (int) $row['ID'];
    $save($element->Update($id, match ($operation) {
        'event' => ['NAME' => 'Приёмка event RU'],
        'withdraw' => ['ACTIVE' => 'N'],
        'recover' => ['ACTIVE' => 'Y', 'NAME' => 'Приёмка restored RU'],
        default => [],
    }));
    $properties = match ($operation) {
        'event' => ['NAME_EN' => 'Acceptance event EN'],
        'reschedule' => [
            'STARTS_AT_UTC' => '2026-12-22T12:00:00Z',
            'REGISTRATION_OPENS_AT_UTC' => '2026-12-22T11:44:59Z',
        ],
        'recover' => ['NAME_EN' => 'Acceptance restored EN'],
        default => [],
    };
    if ($properties !== []) {
        CIBlockElement::SetPropertyValuesEx($id, $blocks['events'], $properties);
    }
}
$event = $lookup('events') ?? throw new RuntimeException('Acceptance event not found after save');
echo json_encode(['uuid' => $event['XML_ID'], 'savedAtMs' => (int) (microtime(true) * 1000)], JSON_THROW_ON_ERROR), "\n";
