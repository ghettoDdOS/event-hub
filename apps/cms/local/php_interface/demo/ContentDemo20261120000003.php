<?php

declare(strict_types=1);

namespace Sprint\Migration;

use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use EventHub\Content\ContentLock;
use EventHub\Content\ContentMutation;
use EventHub\Content\ContentReadiness;
use EventHub\Content\ContentState;
use EventHub\Content\OrganizerBindings;

final class ContentDemo20261120000003 extends Version
{
    private const FIXTURE_ORGANIZER_ID = 'c5192952-14de-4c10-852e-a960b52252fc';

    /** @var string */
    protected $description = 'Create optional bilingual content only in explicitly opted-in test CMS';
    /** @var string */
    protected $moduleVersion = '5.16.1';

    public static function assertEnvironment(string $database): void
    {
        if (PHP_SAPI !== 'cli' || getenv('CMS_ALLOW_DEMO_CONTENT') !== 'yes'
            || (getenv('EVENTHUB_INSTALL_FIXTURES') !== 'yes'
                && !str_ends_with($database, '_test') && $database !== 'cms_gate')) {
            throw new \RuntimeException('Demo content requires explicit fixture opt in');
        }
    }

    public function up(): void
    {
        $db = Application::getConnection();
        if (!$db instanceof MysqliConnection) {
            throw new \RuntimeException('Demo content requires the supported CMS database');
        }
        self::assertEnvironment($db->getDatabase());
        if (!Loader::includeModule('eventhub.content') || !$GLOBALS['USER']->IsAdmin()) {
            throw new \RuntimeException('Demo content requires the installed module and CMS administrator');
        }
        ContentMutation::acquire();
        ContentLock::requireIdle();
        if (!ContentReadiness::isReady()) {
            throw new \RuntimeException('Apply content structure and exact price migrations before demo content');
        }
        $blocks = [];
        $rows = \CIBlock::GetList([], ['TYPE' => 'eventhub', 'CHECK_PERMISSIONS' => 'N']);
        while ($row = $rows->Fetch()) {
            $blocks[$row['CODE']] = (int) $row['ID'];
        }
        $db->startTransaction();
        try {
            [$novosibirsk] = self::create($blocks['cities'], 'eh-demo-novosibirsk', 'Новосибирск', ['NAME_EN' => 'Novosibirsk']);
            [$berlin] = self::create($blocks['cities'], 'eh-demo-berlin', 'Берлин', ['NAME_EN' => 'Berlin']);
            [$topic] = self::create($blocks['topics'], 'eh-demo-engineering', 'Разработка', ['NAME_EN' => 'Engineering']);
            [$speaker] = self::create($blocks['speakers'], 'eh-demo-speaker', 'Алексей Примеров', [
                'NAME_EN' => 'Alex Example', 'POSITION_RU' => 'Инженер', 'POSITION_EN' => 'Engineer',
                'BIO_RU' => self::html('<p>Практика разработки надёжных систем.</p>'),
                'BIO_EN' => self::html('<p>Building reliable systems in practice.</p>'),
            ]);
            [$east] = self::create($blocks['venues'], 'eh-demo-venue-novosibirsk', 'Зал в Новосибирске', [
                'NAME_EN' => 'Novosibirsk Hall', 'CITY' => $novosibirsk, 'TIMEZONE' => 'Asia/Novosibirsk',
                'ADDRESS_RU' => 'Тестовая улица, 1', 'ADDRESS_EN' => '1 Example Street',
            ]);
            [$west] = self::create($blocks['venues'], 'eh-demo-venue-berlin', 'Зал в Берлине', [
                'NAME_EN' => 'Berlin Hall', 'CITY' => $berlin, 'TIMEZONE' => 'Europe/Berlin',
                'ADDRESS_RU' => 'Тестовая площадь, 2', 'ADDRESS_EN' => '2 Example Square',
            ]);
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            foreach ([
                'paid' => ['Практикум по разработке', 'Engineering workshop', $east],
                'free' => ['Открытая встреча', 'Open meetup', $west],
                'future' => ['Будущая регистрация', 'Registration opens later', $west],
                'hidden' => ['Скрытое мероприятие', 'Hidden event', $east],
                'archived' => ['Архивное мероприятие', 'Archived event', $west],
                'draft' => ['Черновик мероприятия', 'Event draft', $east],
            ] as $state => [$ru, $en, $venue]) {
                $properties = ['NAME_EN' => $en];
                if ($state !== 'draft') {
                    $properties += [
                        'DESCRIPTION_RU' => self::html('<p>Обсуждаем практику и обмениваемся опытом.</p>'),
                        'DESCRIPTION_EN' => self::html('<p>Discuss practical approaches and share experience.</p>'),
                        'PROGRAM_RU' => self::html('<p>Доклад, обсуждение и ответы на вопросы.</p>'),
                        'PROGRAM_EN' => self::html('<p>Talk, discussion and questions.</p>'),
                        'VENUE' => $venue, 'SPEAKERS' => [$speaker], 'TOPICS' => [$topic],
                        'SEAT_CAPACITY' => '50', 'PRICE_KOPECKS' => $state === 'free' ? '0' : '150000',
                        'STARTS_AT_UTC' => $now->modify('+14 days')->format('Y-m-d\TH:i:s\Z'),
                        'REGISTRATION_OPENS_AT_UTC' => $now->modify($state === 'future' ? '+7 days' : '-1 day')->format('Y-m-d\TH:i:s\Z'),
                    ];
                }
                [$id, $created] = self::create($blocks['events'], 'eh-demo-' . $state, $ru, $properties, $state !== 'draft');
                if ($created && $state === 'paid' && getenv('EVENTHUB_INSTALL_FIXTURES') === 'yes') {
                    self::assignFixtureOrganizer($id, $blocks['events']);
                }
                if ($created && in_array($state, ['hidden', 'archived'], true)) {
                    if (!(new \CIBlockElement())->Update($id, ['ACTIVE' => 'N'])) {
                        throw new \RuntimeException('Demo event hiding failed');
                    }
                    if ($state === 'archived') {
                        $archive = \CIBlockPropertyEnum::GetList([], ['IBLOCK_ID' => $blocks['events'], 'CODE' => 'ARCHIVED', 'XML_ID' => 'Y'])->Fetch();
                        \CIBlockElement::SetPropertyValuesEx($id, $blocks['events'], ['ARCHIVED' => $archive['ID']]);
                    }
                }
            }
            $db->commitTransaction();
        } catch (\Throwable $error) {
            $db->rollbackTransaction();
            throw $error;
        }
    }

    private static function assignFixtureOrganizer(int $event, int $block): void
    {
        $accounts = UserTable::getList([
            'select' => ['ID', 'XML_ID', 'ACTIVE'],
            'filter' => ['=LOGIN' => 'fixture-organizer'],
            'limit' => 2,
        ])->fetchAll();
        if (count($accounts) !== 1 || $accounts[0]['XML_ID'] !== 'eventhub-fixture-organizer' || $accounts[0]['ACTIVE'] !== 'Y') {
            throw new \RuntimeException('Active CMS organizer fixture account required');
        }
        $user = (int) $accounts[0]['ID'];
        $binding = OrganizerBindings::get($user);
        if ($binding !== null && $binding !== self::FIXTURE_ORGANIZER_ID) {
            throw new \RuntimeException('CMS organizer fixture has a different binding');
        }
        if ($binding === null) {
            OrganizerBindings::bind($user, self::FIXTURE_ORGANIZER_ID);
        }
        \CIBlockElement::SetPropertyValuesEx($event, $block, ['ORGANIZERS' => [self::FIXTURE_ORGANIZER_ID]]);
        if ((ContentState::load($event)['PROPERTIES']['ORGANIZERS'] ?? []) !== [self::FIXTURE_ORGANIZER_ID]) {
            throw new \RuntimeException('CMS organizer fixture assignment was not saved');
        }
    }

    /** @param array<string, mixed> $properties
     *  @return array{int, bool}
     */
    private static function create(int $block, string $code, string $name, array $properties, bool $active = true): array
    {
        $rows = \CIBlockElement::GetList([], ['IBLOCK_ID' => $block, '=CODE' => $code, 'CHECK_PERMISSIONS' => 'N'], false, false, ['ID']);
        $existing = $rows->Fetch();
        if ($existing) {
            if ($rows->Fetch()) {
                throw new \RuntimeException('Ambiguous demo key; preserve editor content for diagnosis');
            }

            return [(int) $existing['ID'], false];
        }
        $id = (int) (new \CIBlockElement())->Add([
            'IBLOCK_ID' => $block, 'CODE' => $code, 'NAME' => $name, 'ACTIVE' => $active ? 'Y' : 'N',
            'PROPERTY_VALUES' => $properties,
        ]);
        if ($id <= 0) {
            throw new \RuntimeException('Demo content creation failed');
        }

        return [$id, true];
    }

    /** @return array{VALUE: array{TEXT: string, TYPE: string}} */
    private static function html(string $text): array
    {
        return ['VALUE' => ['TEXT' => $text, 'TYPE' => 'HTML']];
    }

    public function down(): void
    {
        throw new \RuntimeException('Demo rollback must not delete editor content or publication protections');
    }
}
