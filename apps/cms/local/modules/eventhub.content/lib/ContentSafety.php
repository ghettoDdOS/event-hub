<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Iblock\ElementTable;
use Bitrix\Main\Localization\Loc;

final class ContentSafety
{
    private const RICH_PROPERTIES = [
        'events' => ['DESCRIPTION_RU', 'DESCRIPTION_EN', 'PROGRAM_RU', 'PROGRAM_EN'],
        'speakers' => ['BIO_RU', 'BIO_EN'],
    ];

    /** @param array<string, mixed> $fields */
    public static function beforeAdd(array &$fields): bool
    {
        return self::prepare($fields, (int) ($fields['IBLOCK_ID'] ?? 0));
    }

    /** @param array<string, mixed> $fields */
    public static function beforeUpdate(array &$fields): bool
    {
        $row = ElementTable::getRow(['select' => ['IBLOCK_ID', 'PREVIEW_TEXT', 'PREVIEW_TEXT_TYPE', 'DETAIL_TEXT', 'DETAIL_TEXT_TYPE', 'PREVIEW_PICTURE', 'DETAIL_PICTURE'], 'filter' => ['=ID' => (int) ($fields['ID'] ?? 0)]]);

        return $row === null || self::prepare($fields, (int) $row['IBLOCK_ID'], $row);
    }

    /** @param array<string, mixed> $fields
     *  @param array<string, mixed> $stored
     */
    private static function prepare(array &$fields, int $block, array $stored = []): bool
    {
        $kind = ContentScope::kind($block);
        if ($kind === null) {
            return true;
        }
        try {
            foreach (array_keys($fields) as $key) {
                $canonical = strtoupper(ltrim($key, '~'));
                if (in_array($canonical, ['PROPERTY_VALUES', 'PREVIEW_TEXT', 'DETAIL_TEXT', 'PREVIEW_TEXT_TYPE', 'DETAIL_TEXT_TYPE', 'PREVIEW_PICTURE', 'DETAIL_PICTURE'], true) && $key !== $canonical) {
                    throw new \DomainException('Noncanonical content field');
                }
            }
            foreach (['PREVIEW_TEXT', 'DETAIL_TEXT'] as $text) {
                if ((array_key_exists($text, $fields) || array_key_exists($text . '_TYPE', $fields))
                    && strtolower((string) ($fields[$text . '_TYPE'] ?? $stored[$text . '_TYPE'] ?? 'text')) === 'html') {
                    $fields[$text] = self::html($fields[$text] ?? $stored[$text] ?? '');
                }
            }
            foreach (['PREVIEW_PICTURE', 'DETAIL_PICTURE'] as $picture) {
                if (array_key_exists($picture, $fields)) {
                    self::image($fields[$picture], (int) ($stored[$picture] ?? 0));
                }
            }
            if (isset($fields['PROPERTY_VALUES'])) {
                $fields['PROPERTY_VALUES'] = self::properties($block, $kind, $fields['PROPERTY_VALUES']);
            }
        } catch (\DomainException) {
            Loc::loadMessages(__FILE__);
            $GLOBALS['APPLICATION']->ThrowException(Loc::getMessage('EVENTHUB_CONTENT_UNSAFE_CONTENT'));

            return false;
        }

        return true;
    }

    /** @param array<int|string, mixed> $values */
    public static function propertyValuesEx(int $id, int $block, array $values): void
    {
        self::checkProperties($id, $block, $values);
    }

    /** @param mixed $values
     *  @param int|string|false $code
     *  @param array<int, array<string, mixed>> $selected
     */
    public static function propertyValues(int $id, int $block, mixed $values, int|string|false $code = false, array $selected = []): void
    {
        if ($code !== false) {
            // Native SQL resolves case-insensitive codes and noncanonical numeric selectors.
            foreach ($selected as $property) {
                self::checkProperties($id, $block, [(int) $property['ID'] => $values]);
            }
        } else {
            self::checkProperties($id, $block, $values);
        }
    }

    private static function checkProperties(int $id, int $block, mixed $values): void
    {
        // The supplied block must not hide a content element from scoped validation.
        $row = ElementTable::getRow(['select' => ['IBLOCK_ID'], 'filter' => ['=ID' => $id]]);
        $actual = (int) ($row['IBLOCK_ID'] ?? $block);
        $kind = ContentScope::kind($actual);
        if ($kind !== null && self::properties($actual, $kind, $values) !== $values) {
            throw new \DomainException('Unsafe content property write; use the validated element form');
        }
    }

    /** @return array<int|string, mixed> */
    private static function properties(int $block, string $kind, mixed $values): array
    {
        if (!is_array($values)) {
            throw new \DomainException('Invalid content properties');
        }
        $rows = \CIBlockProperty::GetList([], ['IBLOCK_ID' => $block]);
        while ($property = $rows->Fetch()) {
            if (!in_array($property['CODE'], self::RICH_PROPERTIES[$kind] ?? [], true)) {
                continue;
            }
            foreach ([$property['CODE'], (int) $property['ID']] as $key) {
                if (array_key_exists($key, $values)) {
                    $values[$key] = self::richValue($values[$key]);
                }
            }
        }

        return $values;
    }

    private static function richValue(mixed $value): mixed
    {
        if (is_array($value)) {
            if (array_key_exists('TEXT', $value)) {
                if (!is_string($value['TEXT']) || array_diff(array_keys($value), ['TEXT', 'TYPE']) !== []) {
                    throw new \DomainException('Invalid rich text');
                }
                self::checkText($value['TEXT']);
                if (strtolower((string) ($value['TYPE'] ?? 'html')) !== 'text') {
                    $value['TEXT'] = self::html($value['TEXT']);
                }
            } else {
                foreach ($value as &$item) {
                    $item = self::richValue($item);
                }
                unset($item);
            }
        } elseif (is_string($value)) {
            self::checkText($value);
            // Native HTML properties also accept serialized TEXT/TYPE input.
            $decoded = \CIBlockPropertyHTML::ConvertFromDB([], ['VALUE' => $value]);
            if (is_array($decoded) && strtolower($decoded['VALUE']['TYPE']) !== 'text') {
                $clean = self::html($decoded['VALUE']['TEXT']);
                if ($clean !== $decoded['VALUE']['TEXT']) {
                    $decoded['VALUE']['TEXT'] = $clean;
                    $value = serialize($decoded['VALUE']);
                }
            }
        } elseif ($value !== null && $value !== false) {
            throw new \DomainException('Invalid rich text value');
        }

        return $value;
    }

    private static function html(mixed $text): string
    {
        self::checkText($text);

        $clean = (new RichText())->SanitizeHtml($text);
        self::checkText($clean);

        return $clean;
    }

    private static function checkText(mixed $text): void
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > 63200) {
            throw new \DomainException('Invalid rich text size or encoding');
        }
    }

    private static function image(mixed $file, int $previous): void
    {
        if ($file === null || $file === false || $file === '') {
            return;
        }
        if (!is_array($file)) {
            throw new \DomainException('Image must be a native file upload');
        }
        if (array_diff(array_keys($file), ['name', 'tmp_name', 'size', 'type', 'error', 'description', 'old_file', 'del', 'MODULE_ID', 'COPY_FILE', 'copy', 'external_id']) !== []) {
            throw new \DomainException('Unsupported image metadata');
        }
        if (isset($file['old_file']) && (int) $file['old_file'] !== $previous) {
            throw new \DomainException('Image cannot delete an unrelated file');
        }
        if (($file['del'] ?? '') === 'Y' && empty($file['tmp_name'])) {
            return;
        }
        if (($file['error'] ?? UPLOAD_ERR_OK) === UPLOAD_ERR_NO_FILE && empty($file['tmp_name'])) {
            return;
        }
        if (empty($file['tmp_name']) && empty($file['name']) && empty($file['size'])) {
            return;
        }
        $path = $file['tmp_name'] ?? '';
        if (!is_string($path) || str_contains($path, '://') || !is_file($path)
            || ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            throw new \DomainException('Invalid local image upload');
        }
        clearstatcache(true, $path);
        $size = filesize($path);
        if ($size === false || $size < 1 || $size > 5242880) {
            throw new \DomainException('Image exceeds 5 MiB');
        }
        $types = ['image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp']];
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $name = (string) ($file['name'] ?? '');
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset($types[$mime]) || !in_array($extension, $types[$mime], true)
            || RemoveScriptExtension($name) !== $name
            || (isset($file['type']) && $file['type'] !== $mime)) {
            throw new \DomainException('Unsupported image type');
        }
        $info = getimagesize($path);
        if ($info === false || $info['mime'] !== $mime || $info[0] * $info[1] > 24000000) {
            throw new \DomainException('Invalid image dimensions');
        }
        if (imagecreatefromstring(file_get_contents($path)) === false) {
            throw new \DomainException('Undecodable raster image');
        }
    }
}
