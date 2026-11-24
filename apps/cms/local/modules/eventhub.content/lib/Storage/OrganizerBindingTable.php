<?php

declare(strict_types=1);

namespace EventHub\Content\Storage;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\Field;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

final class OrganizerBindingTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_eventhub_content_organizer_binding';
    }

    /** @return list<Field> */
    public static function getMap(): array
    {
        return [
            (new IntegerField('CMS_USER_ID'))->configurePrimary()->configureRequired(),
            (new StringField('ORGANIZER_ID'))->configureSize(128)->configureRequired(),
            (new DatetimeField('BOUND_AT'))->configureRequired(),
        ];
    }
}
