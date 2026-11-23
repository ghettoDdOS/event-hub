<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserTable;

final class AdminPage
{
    public const PATH = '/bitrix/admin/eventhub_content.php';

    /** @param array<string, mixed> $post */
    public static function submit(array $post): void
    {
        $allowed = match ($post['action'] ?? null) {
            'change' => ['event', 'capacity', 'hide'],
            'assign' => ['event', 'selected'],
            'bind' => ['user', 'organizer'],
            'unbind' => ['user'],
            default => throw new \DomainException('Unknown content action'),
        };
        if (array_diff(array_keys($post), [...$allowed, 'action', 'sessid']) !== []) {
            throw new \DomainException('Unexpected content action fields');
        }
        if ($post['action'] === 'change') {
            ContentAccess::change(self::number($post['event'] ?? null), array_intersect_key($post, array_flip(['capacity', 'hide'])));
            return;
        }
        if ($post['action'] === 'bind' || $post['action'] === 'unbind') {
            $user = self::number($post['user'] ?? null);
            if ($post['action'] === 'bind') {
                OrganizerBindings::bind($user, OrganizerDirectory::id($post['organizer'] ?? null));
            } else {
                OrganizerBindings::unbind($user);
            }
            return;
        }
        ContentAccess::requireEditor();
        ContentMutation::acquire();
        $id = self::number($post['event'] ?? null);
        $row = ContentState::load($id);
        $ids = $post['selected'] ?? [];
        if ($row === null || ContentScope::kind((int) $row['IBLOCK_ID']) !== 'events' || !is_array($ids) || !array_is_list($ids)) {
            throw new \DomainException('Invalid organizer selection');
        }
        \CIBlockElement::SetPropertyValuesEx($id, (int) $row['IBLOCK_ID'], ['ORGANIZERS' => $ids === [] ? false : $ids]);
    }

    /** @param array<string, mixed> $query */
    public static function render(array $query): void
    {
        Loc::loadMessages(__FILE__);
        if (!ContentAccess::editor() && !ContentAccess::organizer()) {
            self::message('DENIED');
            return;
        }
        echo '<main class="eventhub-content-admin">';
        echo '<nav><a href="' . self::url([]) . '">' . self::text('EVENTS') . '</a>';
        if (ContentAccess::administrator()) {
            echo ' | <a href="' . self::url(['bindings' => 'Y']) . '">' . self::text('BINDINGS') . '</a>';
        }
        echo '</nav>';
        try {
            if (isset($query['account']) || ($query['bindings'] ?? '') === 'Y') {
                self::bindings($query);
            } elseif (isset($query['event'])) {
                self::event(self::number($query['event']), $query);
            } else {
                self::events($query);
            }
        } catch (\Throwable $error) {
            self::message('UNAVAILABLE');
        }
        echo '</main>';
    }

    /** @param array<string, mixed> $query */
    private static function events(array $query): void
    {
        echo '<h2>' . self::text('EVENTS') . '</h2>';
        $page = isset($query['page']) ? self::number($query['page']) : 1;
        if ($page > 10000) {
            throw new \DomainException('Invalid page');
        }
        if (ContentAccess::editor()) {
            $rows = \CIBlockElement::GetList(
                ['ID' => 'ASC'],
                ['IBLOCK_TYPE' => 'eventhub', 'IBLOCK_CODE' => 'events', 'CHECK_PERMISSIONS' => 'N'],
                false,
                ['nPageSize' => 20, 'iNumPage' => $page],
                ['ID', 'NAME', 'IBLOCK_ID'],
            );
            $items = [];
            while ($row = $rows->Fetch()) {
                $items[] = $row;
            }
            $next = $page < (int) $rows->NavPageCount;
        } else {
            ['items' => $items, 'next' => $next] = ContentAccess::assignedEvents($page);
        }
        echo '<ul>';
        foreach ($items as $row) {
            echo '<li><a href="' . self::url(['event' => $row['ID']]) . '">' . self::escape($row['NAME']) . '</a></li>';
        }
        echo '</ul>';
        if ($items === []) {
            echo '<p>' . self::text('EMPTY') . '</p>';
        }
        if ($page > 1) {
            echo '<a href="' . self::url(['page' => $page - 1]) . '">' . self::text('PREVIOUS') . '</a> ';
        }
        if ($next) {
            echo '<a href="' . self::url(['page' => $page + 1]) . '">' . self::text('NEXT') . '</a>';
        }
    }

    /** @param array<string, mixed> $query */
    private static function event(int $id, array $query): void
    {
        $editor = ContentAccess::editor();
        $row = $editor ? ContentState::load($id) : ContentAccess::assignedEvent($id);
        if ($row === null || ContentScope::kind((int) $row['IBLOCK_ID']) !== 'events') {
            throw new \DomainException('Event is unavailable');
        }
        echo '<h2>' . self::escape($row['NAME']) . '</h2>';
        if ($editor) {
            $native = '/bitrix/admin/' . \CIBlock::GetAdminElementEditLink((int) $row['IBLOCK_ID'], $id);
            echo '<p><a href="' . self::escape($native) . '">' . self::text('EDIT') . '</a></p>';
            self::selection($query, ['event' => $id], $row['PROPERTIES']['ORGANIZERS'] ?? [], null);
            return;
        }
        self::form('capacity-form', 'CAPACITY', ['event' => $id]);
        self::hidden('action', 'change');
        self::hidden('event', (string) $id);
        echo '<label for="capacity">' . self::text('CAPACITY') . '</label><br><input id="capacity" name="capacity" type="number" min="1" max="2147483647" step="1" required value="'
            . self::escape((string) $row['PROPERTIES']['SEAT_CAPACITY']) . '">';
        self::button('SAVE');
        echo '</form>';
        if ($row['ACTIVE'] === 'Y') {
            self::form('hide-form', 'HIDE', ['event' => $id]);
            self::hidden('action', 'change');
            self::hidden('event', (string) $id);
            self::hidden('hide', 'Y');
            self::button('HIDE');
            echo '</form>';
        } else {
            echo '<p>' . self::text('HIDDEN') . '</p>';
        }
    }

    /** @param array<string, mixed> $query */
    private static function bindings(array $query): void
    {
        if (!ContentAccess::administrator()) {
            throw new \DomainException('Administrator permission is required');
        }
        echo '<h2 id="account-heading">' . self::text('BINDINGS') . '</h2>';
        echo '<form method="get" action="' . self::PATH . '" aria-labelledby="account-heading">';
        self::hidden('lang', LANGUAGE_ID);
        self::hidden('bindings', 'Y');
        echo '<label for="account">' . self::text('ACCOUNT') . '</label><br><input id="account" name="account" type="number" min="1" required value="'
            . self::escape(is_scalar($query['account'] ?? null) ? (string) $query['account'] : '') . '">';
        self::button('OPEN');
        echo '</form>';
        if (!isset($query['account'])) {
            return;
        }
        $id = self::number($query['account']);
        $account = UserTable::getRow(['select' => ['LOGIN'], 'filter' => ['=ID' => $id, '=ACTIVE' => 'Y']]);
        if ($account === null) {
            throw new \DomainException('Account is unavailable');
        }
        echo '<h3>' . self::escape($account['LOGIN']) . '</h3>';
        $bound = OrganizerBindings::get($id);
        if ($bound !== null) {
            echo '<p>' . self::text('BOUND') . ': <code>' . self::escape($bound) . '</code></p>';
            self::form('unbind-form', 'UNBIND', ['account' => $id]);
            self::hidden('action', 'unbind');
            self::hidden('user', (string) $id);
            self::button('UNBIND');
            echo '</form>';
        }
        self::selection($query, ['account' => $id], [], $id);
    }

    /** @param array<string, mixed> $query
     *  @param array<string, int> $target
     *  @param list<string> $selected
     */
    private static function selection(array $query, array $target, array $selected, ?int $account): void
    {
        echo '<h3 id="search-heading">' . self::text('ORGANIZERS') . '</h3>';
        echo '<search><form action="' . self::PATH . '" method="get" aria-labelledby="search-heading">';
        self::hidden('lang', LANGUAGE_ID);
        foreach ($target as $key => $value) {
            self::hidden($key, (string) $value);
        }
        $search = is_string($query['q'] ?? null) ? $query['q'] : '';
        echo '<label for="organizer-query">' . self::text('SEARCH_LABEL') . '</label><br><input id="organizer-query" type="search" name="q" minlength="2" maxlength="128" required value="'
            . self::escape($search) . '" autocapitalize="none" spellcheck="false">';
        self::button('SEARCH');
        echo '</form></search>';
        $options = [];
        foreach ($selected as $id) {
            $options[$id] = $id;
        }
        $next = null;
        if ($search !== '') {
            try {
                $cursor = $query['cursor'] ?? null;
                if ($cursor !== null && !is_string($cursor)) {
                    throw new \DomainException('Invalid search cursor');
                }
                $response = OrganizerDirectory::search($search, 20, $cursor);
                $next = $response['nextCursor'];
                foreach ($response['items'] as $item) {
                    $options[$item['id']] = $item['displayName'];
                }
                if ($response['items'] === []) {
                    echo '<p>' . self::text('EMPTY') . '</p>';
                }
            } catch (\Throwable $error) {
                self::message('DIRECTORY_UNAVAILABLE');
            }
        }
        if ($account !== null && $options === []) {
            return;
        }
        self::form('selection-form', 'ORGANIZERS', $target);
        self::hidden('action', $account === null ? 'assign' : 'bind');
        self::hidden($account === null ? 'event' : 'user', (string) reset($target));
        echo '<fieldset><legend>' . self::text('ORGANIZERS') . '</legend>';
        $index = 0;
        foreach ($options as $id => $label) {
            $id = (string) $id;
            $control = 'organizer-' . ++$index;
            echo '<div><input id="' . $control . '" type="' . ($account === null ? 'checkbox' : 'radio') . '" name="' . ($account === null ? 'selected[]' : 'organizer')
                . '" value="' . self::escape($id) . '"' . (in_array($id, $selected, true) ? ' checked' : '') . ($account !== null ? ' required' : '') . '>'
                . '<label for="' . $control . '">' . self::escape($label) . ' <code>' . self::escape($id) . '</code></label></div>';
        }
        echo '</fieldset>';
        self::button($account === null ? 'SAVE' : 'BIND');
        echo '</form>';
        if ($next !== null) {
            echo '<a href="' . self::url($target + ['q' => $search, 'cursor' => $next]) . '">' . self::text('NEXT') . '</a>';
        }
    }

    /** @param array<string, int> $target */
    private static function form(string $id, string $label, array $target): void
    {
        echo '<form id="' . $id . '" method="post" action="' . self::url($target) . '" aria-label="' . self::text($label) . '">';
        echo bitrix_sessid_post();
    }

    private static function hidden(string $name, string $value): void
    {
        echo '<input type="hidden" name="' . self::escape($name) . '" value="' . self::escape($value) . '">';
    }

    private static function button(string $label): void
    {
        echo ' <button type="submit">' . self::text($label) . '</button>';
    }

    public static function message(string $key): void
    {
        Loc::loadMessages(__FILE__);
        echo '<p role="status" tabindex="-1" class="eventhub-content-message">' . self::text($key) . '</p>';
    }

    /** @param array<string, mixed> $query */
    public static function url(array $query): string
    {
        return self::escape(self::PATH . '?' . http_build_query($query + ['lang' => LANGUAGE_ID]));
    }

    public static function number(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,17}$/D', (string) $value)) {
            throw new \DomainException('Invalid CMS identifier');
        }
        return (int) $value;
    }

    private static function text(string $key): string
    {
        return self::escape((string) Loc::getMessage('EVENTHUB_CONTENT_ADMIN_' . $key));
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
