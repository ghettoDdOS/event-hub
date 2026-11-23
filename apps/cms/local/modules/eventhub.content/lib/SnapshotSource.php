<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\DB\MysqliConnection;

final class SnapshotSource
{
    /** @var array<string, int> */
    private array $blocks = [];
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    /** @var array<int, array<string, mixed>> */
    private array $files = [];
    /** @var array<int, array<string, mixed>> */
    private array $media = [];
    private int $bytes = 0;

    public function __construct(private readonly MysqliConnection $db, private readonly int $deadline) {}

    /** @return list<array<string, mixed>> */
    public function collect(): array
    {
        $blocks = $this->db->query("SELECT ID,CODE FROM b_iblock WHERE IBLOCK_TYPE_ID='eventhub'");
        while ($block = $blocks->fetch()) {
            $this->blocks[$block['CODE']] = (int) $block['ID'];
        }
        if (array_diff(['cities', 'topics', 'venues', 'speakers', 'events'], array_keys($this->blocks)) !== []) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        $events = [];
        $result = $this->db->query("SELECT E.ID FROM b_iblock_element E
            LEFT JOIN b_eventhub_content_protection G ON G.ELEMENT_ID=E.ID
            WHERE E.IBLOCK_ID={$this->blocks['events']} AND (E.ACTIVE='Y' OR G.ELEMENT_ID IS NOT NULL) LIMIT 409601");
        while ($row = $result->fetch()) {
            $events[] = (int) $row['ID'];
            $this->budget();
        }
        $this->load('events', $events);
        $references = ['venues' => [], 'speakers' => [], 'topics' => []];
        foreach ($events as $id) {
            $p = $this->row($id)['PROPERTIES'];
            $references['venues'][] = (int) ($p['VENUE'] ?? 0);
            foreach (['SPEAKERS' => 'speakers', 'TOPICS' => 'topics'] as $code => $kind) {
                array_push($references[$kind], ...array_map('intval', $p[$code] ?? []));
            }
        }
        foreach ($references as $kind => $ids) {
            $this->load($kind, array_values(array_unique($ids)));
        }
        $cities = [];
        foreach (array_unique($references['venues']) as $id) {
            $cities[] = (int) ($this->row($id)['PROPERTIES']['CITY'] ?? 0);
        }
        $this->load('cities', array_values(array_unique($cities)));
        $fileIds = [];
        foreach ($this->rows as $row) {
            foreach (['DETAIL_PICTURE', 'PREVIEW_PICTURE'] as $field) {
                if ((int) $row[$field] > 0) {
                    $fileIds[] = (int) $row[$field];
                }
            }
        }
        foreach (array_chunk(array_unique($fileIds), 100) as $chunk) {
            $this->budget();
            $files = $this->db->query('SELECT ID,SUBDIR,FILE_NAME,FILE_SIZE,CONTENT_TYPE FROM b_file WHERE ID IN (' . implode(',', $chunk) . ')');
            while ($file = $files->fetch()) {
                $this->files[(int) $file['ID']] = $file;
            }
        }
        $documents = [];
        $uuids = [];
        foreach (['cities', 'topics', 'venues', 'speakers', 'events'] as $kind) {
            $group = [];
            foreach ($this->rows as $row) {
                if ($row['IBLOCK_ID'] !== $this->blocks[$kind]) {
                    continue;
                }
                $uuid = $this->uuid($row['ID']);
                if (isset($uuids[$uuid])) {
                    throw new ServiceProblem(503, 'CONTENT_NOT_READY');
                }
                $uuids[$uuid] = true;
                $group[$uuid] = $this->document($kind, $row);
                $this->budget();
            }
            ksort($group, SORT_STRING);
            array_push($documents, ...array_values($group));
        }

        return $documents;
    }

    /** @param list<int> $ids */
    private function load(string $kind, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        if (in_array(0, $ids, true) || count($ids) + count($this->rows) > 409600) {
            throw new ServiceProblem(503, 'CONTENT_LIMIT_EXCEEDED');
        }
        $block = $this->blocks[$kind];
        $definitions = [];
        $result = $this->db->query("SELECT ID,CODE,MULTIPLE,USER_TYPE,PROPERTY_TYPE FROM b_iblock_property WHERE IBLOCK_ID=$block");
        $allowed = match ($kind) {
            'cities', 'topics' => ['NAME_EN'],
            'venues' => ['NAME_EN', 'ADDRESS_RU', 'ADDRESS_EN', 'CITY', 'TIMEZONE'],
            'speakers' => ['NAME_EN', 'BIO_RU', 'BIO_EN', 'POSITION_RU', 'POSITION_EN'],
            'events' => ['NAME_EN', 'DESCRIPTION_RU', 'DESCRIPTION_EN', 'PROGRAM_RU', 'PROGRAM_EN', 'COVER_ALT_RU', 'COVER_ALT_EN', 'VENUE', 'SPEAKERS', 'TOPICS', 'STARTS_AT_UTC', 'REGISTRATION_OPENS_AT_UTC', 'SEAT_CAPACITY', 'PRICE_KOPECKS', 'ORGANIZERS', 'ARCHIVED'],
            default => throw new ServiceProblem(503, 'CONTENT_NOT_READY'),
        };
        while ($property = $result->fetch()) {
            if (in_array($property['CODE'], $allowed, true)) {
                $definitions[(int) $property['ID']] = $property;
            }
        }
        $columns = [];
        $multiple = [];
        foreach ($definitions as $id => $property) {
            if ($property['MULTIPLE'] === 'Y') {
                $multiple[] = $id;
            } else {
                $columns[] = 'S.PROPERTY_' . $id;
            }
        }
        foreach (array_chunk($ids, 100) as $chunk) {
            $this->budget();
            $list = implode(',', $chunk);
            $result = $this->db->query("SELECT E.ID,E.IBLOCK_ID,E.XML_ID,E.NAME,E.ACTIVE,E.ACTIVE_FROM,E.ACTIVE_TO,E.DETAIL_PICTURE,E.PREVIEW_PICTURE,G.ELEMENT_ID AS PROTECTED," . implode(',', $columns) . "
                FROM b_iblock_element E
                INNER JOIN b_iblock_element_prop_s$block S ON S.IBLOCK_ELEMENT_ID=E.ID
                LEFT JOIN b_eventhub_content_protection G ON G.ELEMENT_ID=E.ID AND G.EVENT_UUID=E.XML_ID AND G.IBLOCK_ID=E.IBLOCK_ID
                WHERE E.IBLOCK_ID=$block AND E.ID IN ($list)");
            while ($row = $result->fetch()) {
                $id = (int) $row['ID'];
                $row['ID'] = $id;
                $row['IBLOCK_ID'] = $block;
                $row['PROPERTIES'] = [];
                foreach ($definitions as $propertyId => $property) {
                    $value = $property['MULTIPLE'] === 'Y' ? [] : ($row['PROPERTY_' . $propertyId] ?? '');
                    if ($property['PROPERTY_TYPE'] === 'N' && is_string($value) && preg_match('/^[0-9]+\.0+$/D', $value)) {
                        $value = explode('.', $value)[0];
                    }
                    if ($property['USER_TYPE'] === 'HTML' && is_string($value) && $value !== '') {
                        $decoded = \CIBlockPropertyHTML::ConvertFromDB([], ['VALUE' => $value])['VALUE'];
                        $value = strtolower($decoded['TYPE']) === 'text'
                            ? htmlspecialchars($decoded['TEXT'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                            : (new RichText())->SanitizeHtml($decoded['TEXT']);
                    }
                    $row['PROPERTIES'][$property['CODE']] = $value;
                }
                foreach (array_keys($row) as $key) {
                    if (str_starts_with($key, 'PROPERTY_') || str_starts_with($key, 'DESCRIPTION_')) {
                        unset($row[$key]);
                    }
                }
                $this->bytes += strlen(json_encode($row, JSON_THROW_ON_ERROR));
                $this->rows[$id] = $row;
                $this->budget();
            }
            if ($multiple !== []) {
                $limit = count($chunk) * count($multiple) * 100 + 1;
                $result = $this->db->query("SELECT IBLOCK_ELEMENT_ID,IBLOCK_PROPERTY_ID,VALUE FROM b_iblock_element_prop_m$block WHERE IBLOCK_ELEMENT_ID IN ($list) AND IBLOCK_PROPERTY_ID IN (" . implode(',', $multiple) . ") ORDER BY ID LIMIT $limit");
                $values = 0;
                while ($value = $result->fetch()) {
                    if (++$values >= $limit) {
                        throw new ServiceProblem(503, 'CONTENT_LIMIT_EXCEEDED');
                    }
                    $property = $definitions[(int) $value['IBLOCK_PROPERTY_ID']];
                    if ($value['VALUE'] !== null && $value['VALUE'] !== '') {
                        $this->rows[(int) $value['IBLOCK_ELEMENT_ID']]['PROPERTIES'][$property['CODE']][] = $value['VALUE'];
                        $this->bytes += strlen((string) $value['VALUE']);
                        $this->budget();
                    }
                }
            }
        }
        if ($kind === 'events') {
            $enums = [];
            $result = $this->db->query("SELECT E.ID,E.XML_ID FROM b_iblock_property_enum E INNER JOIN b_iblock_property P ON P.ID=E.PROPERTY_ID WHERE P.IBLOCK_ID=$block AND P.CODE='ARCHIVED'");
            while ($enum = $result->fetch()) {
                $enums[(int) $enum['ID']] = $enum['XML_ID'];
            }
            foreach ($ids as $id) {
                $row = $this->row($id);
                if (empty($row['PROTECTED'])) {
                    throw new ServiceProblem(503, 'CONTENT_NOT_READY');
                }
                $archive = $row['PROPERTIES']['ARCHIVED'] ?? '';
                if ($archive !== '' && !isset($enums[(int) $archive])) {
                    throw new ServiceProblem(503, 'CONTENT_NOT_READY');
                }
                $this->rows[$id]['PROPERTIES']['ARCHIVED'] = $archive === '' ? 'N' : $enums[(int) $archive];
            }
        }
    }

    /** @param array<string, mixed> $row
     *  @return array<string, mixed>
     */
    private function document(string $kind, array $row): array
    {
        $p = $row['PROPERTIES'];
        $base = ['kind' => ['cities' => 'city', 'topics' => 'topic', 'venues' => 'venue', 'speakers' => 'speaker', 'events' => 'event'][$kind], 'id' => $this->uuid($row['ID'])];
        $name = self::pair($row['NAME'], $p['NAME_EN'] ?? '');
        if (in_array($kind, ['cities', 'topics'], true)) {
            return $base + ['name' => $name];
        }
        if ($kind === 'venues') {
            EventTime::timezone($p['TIMEZONE'] ?? '');
            return $base + ['name' => $name, 'address' => self::pair($p['ADDRESS_RU'] ?? '', $p['ADDRESS_EN'] ?? ''),
                'cityId' => $this->reference((int) ($p['CITY'] ?? 0), 'cities'), 'timeZone' => $p['TIMEZONE']];
        }
        if ($kind === 'speakers') {
            return $base + ['name' => $name,
                'biography' => self::optionalPair($p['BIO_RU'] ?? '', $p['BIO_EN'] ?? '', true),
                'position' => self::optionalPair($p['POSITION_RU'] ?? '', $p['POSITION_EN'] ?? '', false),
                'photo' => $this->media((int) $row['PREVIEW_PICTURE'], $name)];
        }
        $price = self::integer($p['PRICE_KOPECKS'] ?? '', 0, 9007199254740991);
        $capacity = self::integer($p['SEAT_CAPACITY'] ?? '', 1, 2147483647);
        $starts = $p['STARTS_AT_UTC'] ?? '';
        $opens = $p['REGISTRATION_OPENS_AT_UTC'] ?? '';
        EventTime::display($starts, 'UTC');
        EventTime::display($opens, 'UTC');
        if (strtotime($opens) >= strtotime($starts) - ($price > 0 ? 900 : 0) || ($row['ACTIVE'] === 'Y' && $p['ARCHIVED'] === 'Y')
            || !empty($row['ACTIVE_FROM']) || !empty($row['ACTIVE_TO'])) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        $organizers = $p['ORGANIZERS'] ?? [];
        if (count($organizers) > 100 || count(array_unique($organizers, SORT_STRING)) !== count($organizers)) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        foreach ($organizers as $id) {
            if (!is_string($id) || !mb_check_encoding($id, 'UTF-8') || mb_strlen($id) < 1 || mb_strlen($id) > 128 || !preg_match('/^\S+$/uD', $id)) {
                throw new ServiceProblem(503, 'CONTENT_NOT_READY');
            }
        }
        sort($organizers, SORT_STRING);
        return $base + ['title' => $name,
            'description' => self::pair($p['DESCRIPTION_RU'] ?? '', $p['DESCRIPTION_EN'] ?? '', true),
            'program' => self::pair($p['PROGRAM_RU'] ?? '', $p['PROGRAM_EN'] ?? '', true),
            'cover' => $this->media((int) $row['DETAIL_PICTURE'], empty($row['DETAIL_PICTURE']) ? $name : self::pair($p['COVER_ALT_RU'] ?? '', $p['COVER_ALT_EN'] ?? '')),
            'venueId' => $this->reference((int) ($p['VENUE'] ?? 0), 'venues'),
            'speakerIds' => $this->references($p['SPEAKERS'] ?? [], 'speakers'), 'topicIds' => $this->references($p['TOPICS'] ?? [], 'topics'),
            'startsAt' => $starts, 'registrationOpensAt' => $opens, 'capacity' => $capacity, 'priceMinor' => $price,
            'currency' => 'RUB', 'status' => $p['ARCHIVED'] === 'Y' ? 'archived' : ($row['ACTIVE'] === 'Y' ? 'published' : 'hidden'), 'organizerIds' => $organizers];
    }

    /** @param array{ru: string, en: string} $alt
     *  @return array<string, mixed>|null
     */
    private function media(int $id, array $alt): ?array
    {
        if ($id <= 0) {
            return null;
        }
        if (isset($this->media[$id])) {
            return $this->media[$id] + ['alt' => $alt];
        }
        $file = $this->files[$id] ?? null;
        $origin = (string) getenv('CMS_MEDIA_ORIGIN');
        $parts = parse_url($origin);
        if (!$file || filter_var($origin, FILTER_VALIDATE_URL) === false || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        $relative = $file['SUBDIR'] . '/' . $file['FILE_NAME'];
        $path = realpath('/var/www/html/upload/' . $relative);
        if ($path === false || !str_starts_with($path, '/var/www/html/upload/') || !is_file($path) || str_contains($relative, '..') || str_contains($relative, '\\')) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        $size = filesize($path);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $info = getimagesize($path);
        $extensions = ['image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp']];
        if ($size === false || $size < 1 || $size > 5242880 || $size !== (int) $file['FILE_SIZE']
            || !isset($extensions[$mime]) || !in_array(strtolower(pathinfo($file['FILE_NAME'], PATHINFO_EXTENSION)), $extensions[$mime], true)
            || RemoveScriptExtension($file['FILE_NAME']) !== $file['FILE_NAME'] || $mime !== $file['CONTENT_TYPE']
            || $info === false || $info[0] * $info[1] > 24000000 || imagecreatefromstring(file_get_contents($path)) === false) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        $url = rtrim($origin, '/') . '/upload/' . implode('/', array_map('rawurlencode', explode('/', $relative)));
        if (strlen($url) > 2048) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        $this->media[$id] = ['url' => $url, 'mediaType' => $mime, 'sizeBytes' => $size];
        return $this->media[$id] + ['alt' => $alt];
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        return $this->rows[$id] ?? throw new ServiceProblem(503, 'CONTENT_NOT_READY');
    }

    private function uuid(int $id): string
    {
        $uuid = $this->row($id)['XML_ID'];
        if (!is_string($uuid) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid)) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        return $uuid;
    }

    private function reference(int $id, string $kind): string
    {
        if ($this->row($id)['IBLOCK_ID'] !== $this->blocks[$kind]) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        return $this->uuid($id);
    }

    /** @param list<string> $values
     *  @return list<string>
     */
    private function references(array $values, string $kind): array
    {
        $ids = array_map(fn(string $value): string => $this->reference((int) $value, $kind), $values);
        if (count($ids) > 100 || count(array_unique($ids)) !== count($ids)) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        sort($ids, SORT_STRING);
        return $ids;
    }

    /** @return array{ru: string, en: string}|null */
    private static function optionalPair(mixed $ru, mixed $en, bool $rich): ?array
    {
        return $ru === '' && $en === '' ? null : self::pair($ru, $en, $rich);
    }

    /** @return array{ru: string, en: string} */
    private static function pair(mixed $ru, mixed $en, bool $rich = false): array
    {
        foreach ([$ru, $en] as $value) {
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > ($rich ? 131072 : 512)
                || !preg_match('/[^\s\p{Z}]/u', $rich ? html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value)) {
                throw new ServiceProblem(503, 'CONTENT_NOT_READY');
            }
        }
        return ['ru' => $ru, 'en' => $en];
    }

    private static function integer(mixed $value, int $min, int $max): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^(0|[1-9][0-9]*)$/D', (string) $value)
            || strlen((string) $value) > strlen((string) $max) || (int) $value < $min || (int) $value > $max) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
        return (int) $value;
    }

    private function budget(): void
    {
        if ($this->bytes > 33554432 || count($this->rows) > 409600) {
            throw new ServiceProblem(503, 'CONTENT_LIMIT_EXCEEDED');
        }
        if (hrtime(true) >= $this->deadline) {
            throw new ServiceProblem(503, 'CONTENT_NOT_READY');
        }
    }
}
