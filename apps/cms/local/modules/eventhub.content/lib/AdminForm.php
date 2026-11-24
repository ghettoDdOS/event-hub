<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Iblock\ElementTable;
use Bitrix\Main\Context;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;

final class AdminForm
{
    public static function beforeShow(\CAdminTabControl $form): void
    {
        if (!$form instanceof \CAdminForm || !preg_match('/^form_element_([1-9][0-9]*)$/D', $form->name, $match)
            || ContentScope::kind((int) $match[1]) === null) {
            return;
        }
        $request = Context::getCurrent()->getRequest();
        if (!$request instanceof HttpRequest) {
            return;
        }
        $id = (int) $request->getQuery('ID');
        $row = $id > 0 && $request->getQuery('action') !== 'copy'
            ? ElementTable::getRow(['select' => ['XML_ID'], 'filter' => ['=ID' => $id, '=IBLOCK_ID' => (int) $match[1]]])
            : null;
        if (isset($form->arFields['XML_ID'])) {
            $uuid = self::escape((string) ($row['XML_ID'] ?? ''));
            $field = &$form->arFields['XML_ID'];
            $field['required'] = false;
            $field['custom_html'] = '';
            $field['html'] = '<td width="40%">UUID</td><td><input type="text" name="XML_ID" id="XML_ID" size="40" value="' . $uuid . '" readonly></td>';
            $field['hidden'] = '<input type="hidden" name="XML_ID" value="' . $uuid . '">';
            unset($field);
        }
        if (ContentScope::kind((int) $match[1]) === 'events') {
            self::organizers($form, $request, (int) $match[1], $id);
            self::timeFields($form, $request, (int) $match[1], $id);
        }
    }

    private static function organizers(\CAdminForm $form, HttpRequest $request, int $block, int $id): void
    {
        $property = ContentTime::definitions($block)['ORGANIZERS'] ?? null;
        if ($property === null || !isset($form->arFields['PROPERTY_' . $property['ID']])) {
            return;
        }
        Loc::loadMessages(__DIR__ . '/AdminPage.php');
        $selected = $id > 0 ? (ContentState::load($id)['PROPERTIES']['ORGANIZERS'] ?? []) : [];
        $hidden = '<span data-eventhub-organizers hidden>';
        foreach ($selected === [] ? [''] : $selected as $index => $value) {
            $hidden .= '<input type="hidden" name="PROP[' . (int) $property['ID'] . '][n' . $index . '][VALUE]" value="' . self::escape($value) . '">';
        }
        $hidden .= '</span>';
        $html = '<div data-eventhub-organizers>' . self::escape(implode(', ', $selected)) . $hidden;
        if ($id > 0 && $request->getQuery('action') !== 'copy') {
            $html .= '<p><a href="' . AdminPage::url(['event' => $id]) . '">'
                . self::escape(Loc::getMessage('EVENTHUB_CONTENT_ADMIN_ORGANIZERS')) . '</a></p>';
        }
        $html .= '</div>';
        $field = &$form->arFields['PROPERTY_' . $property['ID']];
        $field['custom_html'] = '';
        $field['html'] = '<td width="40%">' . self::escape(Loc::getMessage('EVENTHUB_CONTENT_ADMIN_ORGANIZERS')) . '</td><td>' . $html . '</td>';
        $field['hidden'] = $hidden;
    }

    private static function timeFields(\CAdminForm $form, HttpRequest $request, int $block, int $id): void
    {
        Loc::loadMessages(__DIR__ . '/ContentTime.php');
        $properties = ContentTime::definitions($block);
        $posted = $request->getPost('PROP');
        $posted = is_array($posted) ? $posted : [];
        $zone = '';
        try {
            $venue = isset($properties['VENUE'], $posted[$properties['VENUE']['ID']])
                ? ContentTime::single($posted[$properties['VENUE']['ID']])
                : ContentTime::stored($block, $id, 'VENUE');
            if (is_scalar($venue)) {
                $zone = ContentTime::venueTimezone((int) $venue);
            }
        } catch (\DomainException) {
            // An incomplete draft has no effective venue timezone yet.
        }
        foreach (ContentTime::MOMENTS as $code) {
            $property = $properties[$code] ?? null;
            if ($property === null || !isset($form->arFields['PROPERTY_' . $property['ID']])) {
                continue;
            }
            $value = ['local' => '', 'offset' => ''];
            $saved = ContentTime::stored($block, $id, $code);
            $controlZone = $zone;
            try {
                if ($saved !== '' && $zone !== '') {
                    $value = EventTime::display($saved, $zone);
                }
            } catch (\DomainException) {
                // Invalid legacy data must be explicitly corrected, never guessed.
            }
            $edit = $id <= 0 || $request->getQuery('action') === 'copy' || $saved === '';
            try {
                $input = ContentTime::single($posted[$property['ID']] ?? '');
            } catch (\DomainException) {
                $input = '';
            }
            if (is_array($input)) {
                foreach (['LOCAL' => 'local', 'OFFSET' => 'offset'] as $key => $part) {
                    $value[$part] = is_string($input[$key] ?? null) ? $input[$key] : '';
                }
                $controlZone = is_string($input['TIMEZONE'] ?? null) ? $input['TIMEZONE'] : '';
                $edit = ($input['EDIT'] ?? '') === 'Y';
            }
            $prefix = 'PROP[' . (int) $property['ID'] . '][n0][VALUE]';
            $base = 'eventhub_time_' . (int) $property['ID'];
            $html = '<div data-eventhub-time><input type="hidden" name="' . $prefix . '[EDIT]" value="N">'
                . '<input type="checkbox" id="' . $base . '_edit" name="' . $prefix . '[EDIT]" value="Y"' . ($edit ? ' checked' : '') . '>'
                . '<label for="' . $base . '_edit">' . self::escape(Loc::getMessage('EVENTHUB_CONTENT_TIME_CHANGE')) . '</label>';
            foreach ([
                'LOCAL' => ['LOCAL', 'datetime-local', $value['local']],
                'TIMEZONE' => ['ZONE', 'text', $controlZone],
                'OFFSET' => ['OFFSET', 'text', $value['offset']],
            ] as $key => [$label, $type, $current]) {
                $html .= '<div><label for="' . $base . '_' . $key . '">' . self::escape(Loc::getMessage('EVENTHUB_CONTENT_TIME_' . $label)) . '</label><br>'
                    . '<input id="' . $base . '_' . $key . '" name="' . $prefix . '[' . $key . ']" type="' . $type . '" value="' . self::escape($current) . '"'
                    . ($key === 'LOCAL' ? ' step="1"' : ' size="30" maxlength="' . ($key === 'TIMEZONE' ? '64' : '9') . '" autocapitalize="none" spellcheck="false"')
                    . '></div>';
            }
            $html .= '</div>';
            $field = &$form->arFields['PROPERTY_' . $property['ID']];
            $field['custom_html'] = '';
            $title = Loc::getMessage($code === 'STARTS_AT_UTC' ? 'EVENTHUB_CONTENT_TIME_START' : 'EVENTHUB_CONTENT_TIME_OPEN');
            $field['html'] = '<td width="40%">' . self::escape($title) . '</td><td>' . $html . '</td>';
            if ($code === 'STARTS_AT_UTC') {
                // Native admin renders inline scripts; /local remains inaccessible over HTTP.
                $field['html'] .= '<script>' . file_get_contents(dirname(__DIR__) . '/admin-time.js') . '</script>';
            }
            $field['hidden'] = '';
            unset($field);
        }
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
