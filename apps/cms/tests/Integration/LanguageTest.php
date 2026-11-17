<?php

declare(strict_types=1);

use Bitrix\Main\Localization\Loc;
use EventHub\Content\Tests\Support\Cms;

beforeAll(fn() => Cms::boot());

it('loads service resources for both administrative languages', function (): void {
    $file = '/app/local/modules/eventhub.content/install/index.php';
    Loc::loadMessages($file);
    Loc::loadLanguageFile($file, 'en');
    expect(Loc::getMessage('EVENTHUB_CONTENT_NAME', null, 'ru'))->toBe('Контент EventHub')
        ->and(Loc::getMessage('EVENTHUB_CONTENT_NAME', null, 'en'))->toBe('EventHub Content')
        ->and(Loc::getMessage('EVENTHUB_CONTENT_DESCRIPTION', null, 'ru'))->not->toBeEmpty()
        ->and(Loc::getMessage('EVENTHUB_CONTENT_DESCRIPTION', null, 'en'))->not->toBeEmpty();
});
