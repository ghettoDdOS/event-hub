<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\Localization\Loc;
use EventHub\Content\Storage\ProtectionTable;

final class Protection
{
    public static function beforeElementDelete(int $elementId): bool
    {
        try {
            if (ContentMutation::element($elementId)) {
                ContentAccess::requireEditor();
                ContentRevision::invalidate();
                $row = ContentState::load($elementId);
                if ($row !== null && ContentValidation::referencingEvents(ContentScope::kind((int) $row['IBLOCK_ID']), $elementId) !== []) {
                    return self::deny();
                }
            }
        } catch (\DomainException $error) {
            return ContentMutation::deny();
        }

        return self::allowDelete(['=ELEMENT_ID' => $elementId]);
    }

    public static function beforeIblockDelete(int $iblockId): bool
    {
        try {
            if (ContentMutation::block($iblockId)) {
                if (!ContentAccess::administrator()) {
                    throw new \DomainException('CMS administrator permission is required');
                }
                ContentRevision::invalidate();
                // Reject before native type deletion can remove an earlier sibling block.
                if (ProtectionTable::getList(['select' => ['ELEMENT_ID'], 'limit' => 1])->fetch() !== false) {
                    return self::deny();
                }
                $rows = \CIBlockElement::GetList([], ['IBLOCK_ID' => $iblockId, 'CHECK_PERMISSIONS' => 'N'], false, false, ['ID']);
                while ($row = $rows->Fetch()) {
                    if (ContentValidation::referencingEvents(ContentScope::kind($iblockId), (int) $row['ID']) !== []) {
                        return self::deny();
                    }
                }
            }
        } catch (\DomainException $error) {
            return ContentMutation::deny();
        }

        return self::allowDelete(['=IBLOCK_ID' => $iblockId]);
    }

    /** @param array<string, int> $filter */
    private static function allowDelete(array $filter): bool
    {
        if (ProtectionTable::getList(['select' => ['ELEMENT_ID'], 'filter' => $filter, 'limit' => 1])->fetch() === false) {
            return true;
        }
        try {
            ContentMutation::acquire();
        } catch (\DomainException $error) {
            return ContentMutation::deny();
        }

        return self::deny();
    }

    private static function deny(): false
    {
        Loc::loadMessages(__FILE__);
        $GLOBALS['APPLICATION']->ThrowException(Loc::getMessage('EVENTHUB_CONTENT_DELETE_PROTECTED'));

        return false;
    }
}
