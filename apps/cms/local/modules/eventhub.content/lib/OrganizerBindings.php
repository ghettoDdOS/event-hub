<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use EventHub\Content\Storage\OrganizerBindingTable;

final class OrganizerBindings
{
    public static function get(int $user): ?string
    {
        $row = OrganizerBindingTable::getByPrimary($user)->fetch();
        return $row === false ? null : OrganizerDirectory::id($row['ORGANIZER_ID']);
    }

    public static function bind(int $user, string $organizer): void
    {
        self::administrator();
        ContentMutation::acquire();
        $account = UserTable::getByPrimary($user)->fetch();
        if ($account === false || $account['ACTIVE'] !== 'Y') {
            throw new \DomainException('CMS account is not available');
        }
        OrganizerDirectory::verifyMany([$organizer]);
        $fields = ['ORGANIZER_ID' => $organizer, 'BOUND_AT' => new DateTime()];
        $result = OrganizerBindingTable::getByPrimary($user)->fetch() === false
            ? OrganizerBindingTable::add(['CMS_USER_ID' => $user] + $fields)
            : OrganizerBindingTable::update($user, $fields);
        if (!$result->isSuccess()) {
            throw new \DomainException('CMS organizer binding could not be saved');
        }
    }

    public static function unbind(int $user): void
    {
        self::administrator();
        ContentMutation::acquire();
        if (!OrganizerBindingTable::delete($user)->isSuccess()) {
            throw new \DomainException('CMS organizer binding could not be removed');
        }
    }

    private static function administrator(): void
    {
        if (!ContentAccess::administrator()) {
            throw new \DomainException('CMS administrator permission is required');
        }
    }
}
