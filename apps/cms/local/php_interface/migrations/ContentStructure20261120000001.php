<?php

declare(strict_types=1);

namespace Sprint\Migration;

use Bitrix\Main\Loader;

final class ContentStructure20261120000001 extends Version
{
    /** @var string */
    protected $description = 'EventHub bilingual content structure and restricted CMS groups';
    /** @var string */
    protected $moduleVersion = '5.16.1';

    public function up(): void
    {
        if (!Loader::includeModule('iblock') || !$GLOBALS['USER']->IsAdmin()) {
            throw new \RuntimeException('Content migrations require iblock and a CMS administrator');
        }
        $helper = $this->getHelperManager();
        $groups = $helper->UserGroup();
        $marketer = $groups->addGroupIfNotExists('eventhub_content_marketer', [
            'NAME' => 'EventHub: Marketer',
            'DESCRIPTION' => 'Content editing only; no CMS user or role administration',
            'ACTIVE' => 'Y',
            'ANONYMOUS' => 'N',
            'SECURITY_POLICY' => [],
        ]);
        $organizer = $groups->addGroupIfNotExists('eventhub_content_organizer', [
            'NAME' => 'EventHub: Organizer',
            'DESCRIPTION' => 'No native write access; assigned-event actions require separate authorization',
            'ACTIVE' => 'Y',
            'ANONYMOUS' => 'N',
            'SECURITY_POLICY' => [],
        ]);
        if ($marketer <= 2 || $organizer <= 2 || $marketer === $organizer) {
            throw new \RuntimeException('Content role codes must resolve to separate non-system groups');
        }
        $order = 'sort';
        $direction = 'asc';
        $site = \CSite::GetList($order, $direction, ['ACTIVE' => 'Y'])->Fetch();
        if (!$site) {
            throw new \RuntimeException('Content structure requires an active CMS site');
        }
        // The installed edition has no equivalent D7 write API for iblock configuration.
        $iblock = $helper->Iblock();
        $iblock->addIblockTypeIfNotExists([
            'ID' => 'eventhub',
            'SECTIONS' => 'N',
            'IN_RSS' => 'N',
            'LANG' => ['ru' => ['NAME' => 'EventHub'], 'en' => ['NAME' => 'EventHub']],
        ]);
        $ids = [];
        foreach (['cities' => 'Cities', 'topics' => 'Topics', 'venues' => 'Venues', 'speakers' => 'Speakers', 'events' => 'Events'] as $code => $name) {
            $ids[$code] = $iblock->addIblockIfNotExists([
                'IBLOCK_TYPE_ID' => 'eventhub',
                'CODE' => $code,
                'NAME' => $name,
                'LID' => [$site['LID']],
                'VERSION' => 2,
                'RIGHTS_MODE' => 'S',
                'GROUP_ID' => [1 => 'X', 2 => 'D', $marketer => 'W', $organizer => 'D'],
                'INDEX_ELEMENT' => 'N',
                'INDEX_SECTION' => 'N',
                'WORKFLOW' => 'N',
                'BIZPROC' => 'N',
            ]);
            $iblock->saveIblockFields($ids[$code], [
                'NAME' => ['IS_REQUIRED' => 'Y', 'DEFAULT_VALUE' => ''],
                'XML_ID' => ['IS_REQUIRED' => 'Y', 'DEFAULT_VALUE' => ''],
                'ACTIVE' => ['IS_REQUIRED' => 'N', 'DEFAULT_VALUE' => $code === 'events' ? 'N' : 'Y'],
                'ACTIVE_FROM' => ['IS_REQUIRED' => 'N', 'DEFAULT_VALUE' => ''],
                'ACTIVE_TO' => ['IS_REQUIRED' => 'N', 'DEFAULT_VALUE' => ''],
            ]);
        }
        foreach ($ids as $id) {
            $iblock->addPropertyIfNotExists($id, ['CODE' => 'NAME_EN', 'NAME' => 'Name (EN)', 'PROPERTY_TYPE' => 'S']);
        }
        $properties = [
            'venues' => [
                'ADDRESS_RU' => ['NAME' => 'Address (RU)'],
                'ADDRESS_EN' => ['NAME' => 'Address (EN)'],
                'CITY' => ['NAME' => 'City', 'PROPERTY_TYPE' => 'E', 'LINK_IBLOCK_ID' => $ids['cities']],
                'TIMEZONE' => ['NAME' => 'IANA timezone'],
            ],
            'speakers' => [
                'BIO_RU' => ['NAME' => 'Biography (RU)', 'USER_TYPE' => 'HTML'],
                'BIO_EN' => ['NAME' => 'Biography (EN)', 'USER_TYPE' => 'HTML'],
                'POSITION_RU' => ['NAME' => 'Position (RU)'],
                'POSITION_EN' => ['NAME' => 'Position (EN)'],
            ],
            'events' => [
                'DESCRIPTION_RU' => ['NAME' => 'Description (RU)', 'USER_TYPE' => 'HTML'],
                'DESCRIPTION_EN' => ['NAME' => 'Description (EN)', 'USER_TYPE' => 'HTML'],
                'PROGRAM_RU' => ['NAME' => 'Program (RU)', 'USER_TYPE' => 'HTML'],
                'PROGRAM_EN' => ['NAME' => 'Program (EN)', 'USER_TYPE' => 'HTML'],
                'COVER_ALT_RU' => ['NAME' => 'Cover alt (RU)'],
                'COVER_ALT_EN' => ['NAME' => 'Cover alt (EN)'],
                'VENUE' => ['NAME' => 'Venue', 'PROPERTY_TYPE' => 'E', 'LINK_IBLOCK_ID' => $ids['venues']],
                'SPEAKERS' => ['NAME' => 'Speakers', 'PROPERTY_TYPE' => 'E', 'LINK_IBLOCK_ID' => $ids['speakers'], 'MULTIPLE' => 'Y'],
                'TOPICS' => ['NAME' => 'Topics', 'PROPERTY_TYPE' => 'E', 'LINK_IBLOCK_ID' => $ids['topics'], 'MULTIPLE' => 'Y'],
                'STARTS_AT_UTC' => ['NAME' => 'Start (UTC)'],
                'REGISTRATION_OPENS_AT_UTC' => ['NAME' => 'Registration opening (UTC)'],
                'SEAT_CAPACITY' => ['NAME' => 'Seat capacity', 'PROPERTY_TYPE' => 'N'],
                'PRICE_KOPECKS' => ['NAME' => 'Price (RUB kopecks)', 'PROPERTY_TYPE' => 'N'],
                'ORGANIZERS' => ['NAME' => 'EventHub organizer IDs', 'MULTIPLE' => 'Y'],
                'ARCHIVED' => ['NAME' => 'Archived', 'PROPERTY_TYPE' => 'L', 'VALUES' => [
                    ['XML_ID' => 'N', 'VALUE' => 'No', 'DEF' => 'Y', 'SORT' => 10],
                    ['XML_ID' => 'Y', 'VALUE' => 'Yes', 'DEF' => 'N', 'SORT' => 20],
                ]],
            ],
        ];
        foreach ($properties as $code => $definitions) {
            foreach ($definitions as $propertyCode => $definition) {
                $iblock->addPropertyIfNotExists($ids[$code], ['CODE' => $propertyCode] + $definition + [
                    'PROPERTY_TYPE' => 'S',
                    'IS_REQUIRED' => 'N',
                    'MULTIPLE' => 'N',
                ]);
            }
        }
    }

    public function down(): void
    {
        throw new \RuntimeException('Content structure rollback is non-destructive; keep content, roles and compatible protection code');
    }
}
