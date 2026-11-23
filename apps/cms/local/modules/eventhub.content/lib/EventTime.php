<?php

declare(strict_types=1);

namespace EventHub\Content;

final class EventTime
{
    public static function timezone(string $name): \DateTimeZone
    {
        if (!in_array($name, \DateTimeZone::listIdentifiers(), true)) {
            throw new \DomainException('Select an IANA timezone');
        }

        return new \DateTimeZone($name);
    }

    public static function fromLocal(string $local, string $timezone, ?string $offset = null): string
    {
        $zone = self::timezone($timezone);
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $local)) {
            $local .= ':00';
        }
        $naive = self::parse($local, 'Y-m-d\TH:i:s');
        $timestamp = $naive->getTimestamp();
        $candidates = [];
        // IANA transitions can skip a whole date; do not assume a one-hour DST change.
        foreach ($zone->getTransitions($timestamp - 172800, $timestamp + 172800) as $transition) {
            $instant = $naive->setTimestamp($timestamp - $transition['offset']);
            $display = $instant->setTimezone($zone);
            if ($display->format('Y-m-d\TH:i:s') === $local) {
                $candidates[self::offset($display)] = $instant->format('Y-m-d\TH:i:s\Z');
            }
        }
        if ($offset !== null && $offset !== '') {
            if (!isset($candidates[$offset])) {
                throw new \DomainException('Offset does not match this local time in the venue timezone');
            }

            return $candidates[$offset];
        }
        if (count($candidates) !== 1) {
            throw new \DomainException('Local time does not exist or requires an explicit UTC offset');
        }

        return reset($candidates);
    }

    /** @return array{local: string, offset: string} */
    public static function display(string $utc, string $timezone): array
    {
        $date = self::parse($utc, 'Y-m-d\TH:i:s\Z')->setTimezone(self::timezone($timezone));

        return ['local' => $date->format('Y-m-d\TH:i:s'), 'offset' => self::offset($date)];
    }

    private static function offset(\DateTimeImmutable $date): string
    {
        $seconds = abs($date->getOffset());

        return sprintf('%s%02d:%02d', $date->getOffset() < 0 ? '-' : '+', intdiv($seconds, 3600), intdiv($seconds % 3600, 60))
            . ($seconds % 60 === 0 ? '' : sprintf(':%02d', $seconds % 60));
    }

    private static function parse(string $value, string $format): \DateTimeImmutable
    {
        try {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
        } catch (\ValueError) {
            $date = false;
        }
        if ($date === false || $date->format($format) !== $value) {
            throw new \DomainException('Invalid date/time');
        }

        return $date;
    }
}
