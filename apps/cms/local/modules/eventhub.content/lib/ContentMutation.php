<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Iblock\ElementTable;
use Bitrix\Main\ModuleTable;
use Bitrix\Main\Localization\Loc;

final class ContentMutation
{
    /** @param array<string, mixed> $fields */
    public static function beforeAdd(array &$fields): bool
    {
        return self::before($fields, false);
    }

    /** @param array<string, mixed> $fields */
    public static function beforeUpdate(array &$fields): bool
    {
        return self::before($fields, true);
    }

    /** @param array<string, mixed> $fields */
    private static function before(array $fields, bool $update): bool
    {
        try {
            $scoped = $update
                ? (self::element((int) ($fields['ID'] ?? 0)) || self::block((int) ($fields['IBLOCK_ID'] ?? 0)))
                : self::block((int) ($fields['IBLOCK_ID'] ?? 0));
            if ($scoped && $update && ContentState::load((int) $fields['ID']) === null) {
                throw new \DomainException('Content no longer exists');
            }
            if ($scoped) {
                ContentAccess::nativeWrite($fields, $update);
                ContentRevision::invalidate();
            }
        } catch (\DomainException $error) {
            return self::deny();
        }

        return true;
    }

    /** @param array<int, array<string, mixed>> $selected */
    public static function properties(int $id, int $block, mixed $values = null, mixed $selector = null, array $selected = []): void
    {
        if (!self::element($id) && !self::block($block)) {
            return;
        }
        $row = ContentState::load($id);
        if ($row === null || (int) $row['IBLOCK_ID'] !== $block) {
            throw new \DomainException('Content property target no longer matches');
        }
        ContentAccess::propertyWrite($id, $values, $selector, $selected);
        ContentRevision::invalidate();
        $selected = is_array($selector) ? $selector : $selected;
        $current = [];
        foreach (ContentTime::definitions($block) as $property) {
            $current[(int) $property['ID']] = $property;
        }
        foreach ($selected as $property) {
            $live = $current[(int) $property['ID']] ?? null;
            foreach (['CODE', 'PROPERTY_TYPE', 'USER_TYPE', 'MULTIPLE', 'VERSION', 'LINK_IBLOCK_ID'] as $key) {
                if ($live === null || (string) ($live[$key] ?? '') !== (string) ($property[$key] ?? '')) {
                    unset($GLOBALS['BX_IBLOCK_PROP_CACHE'][$block]);
                    throw new \DomainException('Content metadata changed; retry the complete property operation');
                }
            }
        }
    }

    public static function element(int $id): bool
    {
        // Classification only. All validation reloads content after acquiring ownership.
        $row = ElementTable::getRow(['select' => ['IBLOCK_ID'], 'filter' => ['=ID' => $id]]);

        return $row !== null && self::block((int) $row['IBLOCK_ID']);
    }

    public static function block(int $id): bool
    {
        if (ContentScope::kind($id) === null) {
            return false;
        }
        self::acquire();

        return true;
    }

    public static function acquire(): void
    {
        ContentLock::acquire();
        if (ModuleTable::getByPrimary(Module::ID)->fetch() === false) {
            throw new \DomainException('Content protection was disabled; reload the operation');
        }
    }

    public static function deny(): false
    {
        Loc::loadMessages(__FILE__);
        $GLOBALS['APPLICATION']->ThrowException(Loc::getMessage('EVENTHUB_CONTENT_MUTATION_BUSY'));

        return false;
    }

    public static function beforeRequest(): void
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        $parameters = $_POST + $_GET;
        $route = basename(is_string($path) ? $path : '');
        if (!str_starts_with((string) $path, '/bitrix/admin/')) {
            return;
        }
        if (in_array($route, ['partner_modules.php', 'module_admin.php'], true)) {
            if (($parameters['id'] ?? $parameters['ID'] ?? '') === Module::ID) {
                self::acquire();
            }

            return;
        }
        if (!in_array($route, ['iblock_element_edit.php', 'iblock_element_admin.php', 'iblock_list_admin.php', 'iblock_admin.php', 'iblock_edit.php', 'iblock_type_admin.php', 'iblock_type_edit.php'], true)) {
            return;
        }
        if (($parameters['type'] ?? '') === 'eventhub'
            || (in_array($route, ['iblock_type_admin.php', 'iblock_type_edit.php'], true) && ($parameters['ID'] ?? '') === 'eventhub')) {
            self::acquire();

            return;
        }
        $block = (int) ($parameters['IBLOCK_ID'] ?? 0);
        if ($block > 0 && self::block($block)) {
            return;
        }
        foreach ((array) ($parameters['ID'] ?? []) as $id) {
            if (in_array($route, ['iblock_admin.php', 'iblock_edit.php'], true)) {
                self::block((int) $id);
            } else {
                self::element((int) $id);
            }
        }
    }
}
