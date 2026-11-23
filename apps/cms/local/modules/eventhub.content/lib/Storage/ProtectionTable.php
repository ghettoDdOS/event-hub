<?php

declare(strict_types=1);

namespace EventHub\Content\Storage;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\Field;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

final class ProtectionTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_eventhub_content_protection';
    }

    /** @return list<Field> */
    public static function getMap(): array
    {
        return [
            (new IntegerField('ELEMENT_ID'))->configurePrimary()->configureRequired(),
            (new IntegerField('IBLOCK_ID'))->configureRequired(),
            (new StringField('EVENT_UUID'))->configureSize(36)->configureRequired(),
            (new DatetimeField('PROTECTED_AT'))->configureRequired(),
        ];
    }
}
