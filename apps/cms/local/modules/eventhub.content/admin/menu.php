<?php

declare(strict_types=1);

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use EventHub\Content\ContentAccess;

if (!Loader::includeModule('eventhub.content') || !ContentAccess::editor() && !ContentAccess::organizer()) {
    return false;
}
Loc::loadMessages(dirname(__DIR__) . '/lib/AdminPage.php');

return [
    'parent_menu' => 'global_menu_content',
    'section' => 'eventhub',
    'sort' => 100,
    'text' => 'EventHub',
    'title' => 'EventHub',
    'icon' => 'iblock_menu_icon_types',
    'page_icon' => 'iblock_page_icon_types',
    'items_id' => 'eventhub_content',
    'items' => [
        ['text' => Loc::getMessage('EVENTHUB_CONTENT_ADMIN_EVENTS'), 'url' => 'eventhub_content.php?lang=' . LANGUAGE_ID],
    ],
];
