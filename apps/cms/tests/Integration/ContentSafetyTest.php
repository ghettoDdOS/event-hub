<?php

declare(strict_types=1);

use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\IblockFixture;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

function contentSafetyHtml(string $text): array
{
    return [['VALUE' => ['TEXT' => $text, 'TYPE' => 'HTML'], 'DESCRIPTION' => '']];
}

function contentSafetyText(int $block, int $id, string $code): string
{
    return CIBlockElement::GetProperty($block, $id, [], ['CODE' => $code])->Fetch()['VALUE']['TEXT'];
}

it('sanitizes both languages through native Add and Update and preserves safe formatting after reading', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $blocks = ContentMigrationFixture::blocks();
        foreach ([
            'events' => ['DESCRIPTION_RU', 'DESCRIPTION_EN', 'PROGRAM_RU', 'PROGRAM_EN'],
            'speakers' => ['BIO_RU', 'BIO_EN'],
        ] as $kind => $codes) {
            $properties = [];
            foreach ($codes as $code) {
                $properties[$code] = contentSafetyHtml('<p onclick="bad()">Текст &amp; Text <strong>safe</strong><script>bad()</script><img src=x onerror=bad()></p>');
            }
            $element = new CIBlockElement();
            $id = (int) $element->Add(['IBLOCK_ID' => $blocks[$kind], 'NAME' => $kind, 'ACTIVE' => 'N', 'PROPERTY_VALUES' => $properties]);
            expect($id)->toBeGreaterThan(0);
            foreach ($codes as $code) {
                expect(contentSafetyText($blocks[$kind], $id, $code))->toBe('<p>Текст &amp; Text <strong>safe</strong></p>');
            }
            $props = ContentMigrationFixture::properties($blocks[$kind]);
            $properties = [];
            foreach ($codes as $code) {
                $properties[$props[$code]['ID']] = contentSafetyHtml('<p style="color:red">Updated <em>text</em><iframe src="https://evil.test"></iframe></p>');
            }
            expect($element->Update($id, ['PROPERTY_VALUES' => $properties]))->toBeTrue();
            foreach ($codes as $code) {
                expect(contentSafetyText($blocks[$kind], $id, $code))->toBe('<p>Updated <em>text</em></p>');
            }
        }
    });
});

it('removes unsafe link schemes and credentials while retaining absolute https and mailto links', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $element = new CIBlockElement();
        $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Links', 'ACTIVE' => 'N']);
        foreach ([
            'javascript:alert(1)', 'jav&#x61;script:alert(1)', 'data:text/html,bad', '//evil.test/x',
            '/relative', 'http://example.test', 'https://user:pass@example.test/x', 'file:///etc/passwd',
            "https://example.test/&#10;bad", 'https://example.test\\@evil.test', 'mailto:editor@example.test?subject=bad',
        ] as $url) {
            expect($element->Update($id, ['PROPERTY_VALUES' => ['DESCRIPTION_RU' => contentSafetyHtml('<a href="' . $url . '" target="_blank">Link</a>')]]))->toBeTrue();
            expect(contentSafetyText($block, $id, 'DESCRIPTION_RU'))->toBe('<a>Link</a>');
        }
        foreach (['https://example.test/path?q=1&amp;x=2', 'mailto:editor@example.test'] as $url) {
            expect($element->Update($id, ['PROPERTY_VALUES' => ['DESCRIPTION_EN' => contentSafetyHtml('<a href="' . $url . '">Link</a>')]]))->toBeTrue();
            expect(contentSafetyText($block, $id, 'DESCRIPTION_EN'))->toBe('<a href="' . $url . '">Link</a>');
        }
    });
});

it('rejects unsafe direct property writes before changing either language', function (string $setter, bool $numeric): void {
    ContentMigrationFixture::run(function (VersionManager $manager) use ($setter, $numeric): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $props = ContentMigrationFixture::properties($block);
        $element = new CIBlockElement();
        $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Original', 'ACTIVE' => 'N', 'PROPERTY_VALUES' => [
            'DESCRIPTION_RU' => contentSafetyHtml('<p>RU original</p>'),
            'DESCRIPTION_EN' => contentSafetyHtml('<p>EN original</p>'),
        ]]);
        $key = $numeric ? $props['DESCRIPTION_RU']['ID'] : 'DESCRIPTION_RU';
        $write = static function () use ($setter, $block, $id, $key): void {
            if ($setter === 'SetPropertyValues') {
                CIBlockElement::SetPropertyValues($id, $block, contentSafetyHtml('<p onclick="bad()">Bad</p>'), $key);
            } else {
                CIBlockElement::SetPropertyValuesEx($id, $block, [
                    $key => contentSafetyHtml('<p onclick="bad()">Bad</p>'),
                    'DESCRIPTION_EN' => contentSafetyHtml('<p>Must not change</p>'),
                ]);
            }
        };
        expect($write)->toThrow(DomainException::class)
            ->and(contentSafetyText($block, $id, 'DESCRIPTION_RU'))->toBe('<p>RU original</p>')
            ->and(contentSafetyText($block, $id, 'DESCRIPTION_EN'))->toBe('<p>EN original</p>');
        if ($setter === 'SetPropertyValues') {
            CIBlockElement::SetPropertyValues($id, $block, contentSafetyHtml('<p>Allowed</p>'), $key);
        } else {
            CIBlockElement::SetPropertyValuesEx($id, $block, [$key => contentSafetyHtml('<p>Allowed</p>')]);
        }
        expect(contentSafetyText($block, $id, 'DESCRIPTION_RU'))->toBe('<p>Allowed</p>');
    });
})->with([
    ['SetPropertyValues', false], ['SetPropertyValues', true],
    ['SetPropertyValuesEx', false], ['SetPropertyValuesEx', true],
]);

it('keeps external iblock HTML unchanged', function (): void {
    IblockFixture::run(function (IblockFixture $fixture): void {
        $element = new CIBlockElement();
        $id = (int) $element->Add(['IBLOCK_ID' => $fixture->iblockId, 'NAME' => 'External', 'DETAIL_TEXT_TYPE' => 'html', 'DETAIL_TEXT' => '<div>External</div>']);
        expect(CIBlockElement::GetByID($id)->Fetch()['DETAIL_TEXT'])->toBe('<div>External</div>');
    });
});

it('sanitizes native text when its stored or newly selected type is HTML', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $element = new CIBlockElement();
        $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Native text', 'ACTIVE' => 'N', 'DETAIL_TEXT_TYPE' => 'html', 'DETAIL_TEXT' => '<p>Original</p>']);
        expect($element->Update($id, ['DETAIL_TEXT' => '<p onclick="bad()">Updated</p>']))->toBeTrue()
            ->and(CIBlockElement::GetByID($id)->Fetch()['DETAIL_TEXT'])->toBe('<p>Updated</p>');
        expect($element->Update($id, ['DETAIL_TEXT_TYPE' => 'text', 'DETAIL_TEXT' => '<img src=x onerror=bad()>Text']))->toBeTrue();
        expect($element->Update($id, ['DETAIL_TEXT_TYPE' => 'html']))->toBeTrue()
            ->and(CIBlockElement::GetByID($id)->Fetch()['DETAIL_TEXT'])->toBe('Text');
        expect($element->Update($id, ['~DETAIL_TEXT' => "'<script>bad()</script>'"]))->toBeFalse();
        $GLOBALS['APPLICATION']->ResetException();
    });
});

it('validates serialized property inputs and refuses oversized text without native truncation', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['speakers'];
        $element = new CIBlockElement();
        $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Speaker', 'PROPERTY_VALUES' => ['BIO_RU' => contentSafetyHtml('<p>Original</p>')]]);
        $serialized = serialize(['TEXT' => '<script>bad()</script><p>Changed</p>', 'TYPE' => 'HTML']);
        expect(fn() => CIBlockElement::SetPropertyValuesEx($id, $block, ['BIO_RU' => $serialized]))->toThrow(DomainException::class)
            ->and(contentSafetyText($block, $id, 'BIO_RU'))->toBe('<p>Original</p>');
        foreach (['HTML', 'text', 'expanded'] as $type) {
            expect($element->Update($id, ['NAME' => 'Must not change', 'PROPERTY_VALUES' => ['BIO_RU' => [
                ['VALUE' => ['TEXT' => $type === 'expanded' ? str_repeat('&', 20000) : str_repeat('a', 63201), 'TYPE' => $type === 'text' ? 'text' : 'HTML'], 'DESCRIPTION' => ''],
            ]]]))->toBeFalse()
                ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Speaker')
                ->and(contentSafetyText($block, $id, 'BIO_RU'))->toBe('<p>Original</p>');
            $GLOBALS['APPLICATION']->ResetException();
        }
    });
});

it('rejects ambiguous property wrappers on every native write path before applying other fields', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        foreach (['events' => 'DESCRIPTION_RU', 'speakers' => 'BIO_RU'] as $kind => $code) {
            $block = ContentMigrationFixture::blocks()[$kind];
            $property = ContentMigrationFixture::properties($block)[$code]['ID'];
            $element = new CIBlockElement();
            $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Original', 'ACTIVE' => 'N', 'PROPERTY_VALUES' => [$code => contentSafetyHtml('<p>Original</p>')]]);
            foreach ([$code, $property] as $key) {
                $wrapper = ['VALUE' => ['TEXT' => '<script>bad()</script><p onclick="bad()">X</p>', 'TYPE' => 'HTML'], 'DESCRIPTION' => '', 'TEXT' => 'harmless', 'TYPE' => 'text'];
                foreach ([$wrapper, [$wrapper]] as $payload) {
                    expect($element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Must not exist', 'ACTIVE' => 'N', 'PROPERTY_VALUES' => [$key => $payload]]))->toBeFalse();
                    $GLOBALS['APPLICATION']->ResetException();
                    expect($element->Update($id, ['NAME' => 'Must not change', 'PROPERTY_VALUES' => [$key => $payload]]))->toBeFalse();
                    $GLOBALS['APPLICATION']->ResetException();
                    expect(fn() => CIBlockElement::SetPropertyValues($id, $block, $payload, $key))->toThrow(DomainException::class)
                        ->and(fn() => CIBlockElement::SetPropertyValuesEx($id, $block, [$key => $payload]))->toThrow(DomainException::class)
                        ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Original')
                        ->and(contentSafetyText($block, $id, $code))->toBe('<p>Original</p>');
                }
            }
        }
    });
});

it('rejects unsafe property selector aliases that native SQL resolves to a rich text property', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $property = ContentMigrationFixture::properties($block)['DESCRIPTION_RU']['ID'];
        $id = (int) (new CIBlockElement())->Add(['IBLOCK_ID' => $block, 'NAME' => 'Original', 'ACTIVE' => 'N', 'PROPERTY_VALUES' => ['DESCRIPTION_RU' => contentSafetyHtml('<p>Original</p>')]]);
        foreach (['description_ru', '00' . $property, $property . 'suffix', '+' . $property] as $selector) {
            $rejected = false;
            try {
                CIBlockElement::SetPropertyValues($id, $block, contentSafetyHtml('<script>bad()</script><p>Unsafe</p>'), $selector);
            } catch (DomainException) {
                $rejected = true;
            }
            expect(contentSafetyText($block, $id, 'DESCRIPTION_RU'))->toBe('<p>Original</p>')
                ->and($rejected)->toBeTrue();
            CIBlockElement::SetPropertyValues($id, $block, contentSafetyHtml('<p>Allowed</p>'), $selector);
            expect(contentSafetyText($block, $id, 'DESCRIPTION_RU'))->toBe('<p>Allowed</p>');
            CIBlockElement::SetPropertyValues($id, $block, contentSafetyHtml('<p>Original</p>'), 'DESCRIPTION_RU');
        }
    });
});

it('does not let native file metadata replace validated local image bytes', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $path = tempnam('/tmp', 'eh-metadata-');
        $image = imagecreatetruecolor(2, 2);
        imagepng($image, $path);
        $upload = ['name' => 'image.png', 'tmp_name' => $path, 'type' => 'image/png', 'size' => filesize($path)];
        $element = new CIBlockElement();
        try {
            $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Original', 'ACTIVE' => 'N', 'DETAIL_PICTURE' => $upload]);
            $original = CIBlockElement::GetByID($id)->Fetch()['DETAIL_PICTURE'];
            foreach ([
                $upload + ['content' => '<svg><script>bad()</script></svg>'],
                $upload + ['HANDLER_ID' => 999],
                ['b_file' => $original, 'description' => 'Unverified reference'],
                ['ID' => $original, 'description' => 'Unverified reference'],
                ['external' => true, 'SUBDIR' => '//example.test', 'FILE_NAME' => 'x.png', 'description' => 'Unverified reference'],
            ] as $payload) {
                expect($element->Update($id, ['NAME' => 'Must not change', 'DETAIL_PICTURE' => $payload]))->toBeFalse()
                    ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Original')
                    ->and(CIBlockElement::GetByID($id)->Fetch()['DETAIL_PICTURE'])->toBe($original);
                $GLOBALS['APPLICATION']->ResetException();
            }
            expect($element->Update($id, ['DETAIL_PICTURE' => ['b_file' => $original]]))->toBeTrue()
                ->and(CIBlockElement::GetByID($id)->Fetch()['DETAIL_PICTURE'])->toBe($original);
            expect($element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Must not exist', 'ACTIVE' => 'N', 'DETAIL_PICTURE' => $upload + ['old_file' => $original]]))->toBeFalse()
                ->and(CFile::GetFileArray($original))->not->toBeFalse();
            $GLOBALS['APPLICATION']->ResetException();
        } finally {
            unlink($path);
        }
    });
});

it('verifies native images from actual bytes and preserves the old file on rejected edits', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['events'];
        $path = tempnam('/tmp', 'eh-media-');
        $image = imagecreatetruecolor(2, 2);
        imagepng($image, $path);
        $upload = ['name' => 'cover.png', 'tmp_name' => $path, 'type' => 'image/png', 'size' => filesize($path), 'error' => UPLOAD_ERR_OK];
        $element = new CIBlockElement();
        try {
            $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Image', 'ACTIVE' => 'N', 'DETAIL_PICTURE' => $upload]);
            expect($id)->toBeGreaterThan(0);
            $original = CIBlockElement::GetByID($id)->Fetch()['DETAIL_PICTURE'];
            expect((int) $original)->toBeGreaterThan(0);
            foreach ([
                array_replace($upload, ['name' => 'cover.php']),
                array_replace($upload, ['name' => 'cover.php.png']),
                array_replace($upload, ['name' => 'cover.svg']),
                array_replace($upload, ['type' => 'image/jpeg']),
                array_replace($upload, ['tmp_name' => 'https://example.test/remote.png']),
                (int) $original,
            ] as $bad) {
                expect($element->Update($id, ['NAME' => 'Must not change', 'DETAIL_PICTURE' => $bad]))->toBeFalse()
                    ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Image')
                    ->and(CIBlockElement::GetByID($id)->Fetch()['DETAIL_PICTURE'])->toBe($original);
                $GLOBALS['APPLICATION']->ResetException();
            }
            file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg"><script>bad()</script></svg>');
            expect($element->Update($id, ['DETAIL_PICTURE' => $upload]))->toBeFalse();
            $GLOBALS['APPLICATION']->ResetException();
            // The claimed size remains tiny while the actual local file exceeds the contract.
            $file = fopen($path, 'wb');
            ftruncate($file, 5242881);
            fclose($file);
            expect($element->Update($id, ['DETAIL_PICTURE' => $upload]))->toBeFalse()
                ->and(CIBlockElement::GetByID($id)->Fetch()['DETAIL_PICTURE'])->toBe($original);
            $GLOBALS['APPLICATION']->ResetException();
            imagepng($image, $path);
            $copy = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Copy image', 'ACTIVE' => 'N', 'DETAIL_PICTURE' => CFile::MakeFileArray($original)]);
            expect($copy)->toBeGreaterThan(0)
                ->and((int) CIBlockElement::GetByID($copy)->Fetch()['DETAIL_PICTURE'])->toBeGreaterThan(0)
                ->and(CIBlockElement::GetByID($id)->Fetch()['DETAIL_PICTURE'])->toBe($original);
        } finally {
            unlink($path);
        }
    });
});

it('stores decodable JPEG and WebP images and rejects a truncated raster without warnings', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue();
        $block = ContentMigrationFixture::blocks()['speakers'];
        $path = tempnam('/tmp', 'eh-raster-');
        $image = imagecreatetruecolor(2, 2);
        $element = new CIBlockElement();
        try {
            foreach (['image/jpeg' => ['imagejpeg', 'photo.jpg'], 'image/webp' => ['imagewebp', 'photo.webp']] as $mime => [$writer, $name]) {
                $writer($image, $path);
                clearstatcache(true, $path);
                $id = (int) $element->Add(['IBLOCK_ID' => $block, 'NAME' => 'Photo', 'PREVIEW_PICTURE' => [
                    'name' => $name, 'tmp_name' => $path, 'type' => $mime, 'size' => filesize($path), 'error' => UPLOAD_ERR_OK,
                ]]);
                expect($id)->toBeGreaterThan(0);
                $file = CFile::GetFileArray(CIBlockElement::GetByID($id)->Fetch()['PREVIEW_PICTURE']);
                expect($file['CONTENT_TYPE'])->toBe($mime);
            }
            imagepng($image, $path);
            $png = file_get_contents($path);
            file_put_contents($path, substr($png, 0, 40));
            expect($element->Update($id, ['NAME' => 'Must not change', 'PREVIEW_PICTURE' => [
                'name' => 'broken.png', 'tmp_name' => $path, 'type' => 'image/png', 'size' => 40, 'error' => UPLOAD_ERR_OK,
            ]]))->toBeFalse()
                ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Photo');
            $GLOBALS['APPLICATION']->ResetException();
        } finally {
            unlink($path);
        }
    });
});
