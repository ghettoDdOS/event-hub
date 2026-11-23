<?php

declare(strict_types=1);

use Bitrix\Main\Localization\Loc;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use Sprint\Migration\VersionManager;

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

it('returns understandable localized errors when native content guards reject a write', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['cities'];
        $element = new CIBlockElement();
        $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Original', 'ACTIVE' => 'N']);
        expect($id)->toBeGreaterThan(0);
        $previous = Loc::getCurrentLang();
        try {
            foreach (['ru' => ['UUID', 'текст'], 'en' => ['UUID', 'text']] as $language => [$identity, $safety]) {
                Loc::setCurrentLang($language);
                expect($element->Update($id, ['XML_ID' => 'tampered']))->toBeFalse()
                    ->and($element->LAST_ERROR)->toContain($identity);
                $GLOBALS['APPLICATION']->ResetException();
                expect($element->Update($id, ['DETAIL_PICTURE' => ['name' => 'bad.svg', 'tmp_name' => 'https://bad.test/image']]))->toBeFalse()
                    ->and($element->LAST_ERROR)->toContain($safety);
                $GLOBALS['APPLICATION']->ResetException();
            }
        } finally {
            Loc::setCurrentLang($previous);
            $GLOBALS['APPLICATION']->ResetException();
        }
    });
});
