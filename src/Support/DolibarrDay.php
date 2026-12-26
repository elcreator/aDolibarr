<?php

namespace Elcreator\aDolibarr\Support;

/**
 * Calendar days in the time zone Dolibarr works in. Dolibarr keeps only the day of an order, an invoice or a credit
 * note, and its API gives it as the midnight of that day in the zone of its server, which the API does not name. The
 * connection field `time_zone` names it. The date of a payment is taken for a day in the same way.
 */
final class DolibarrDay
{
    /** The connection setting with the time zone, an IANA name. */
    public const FIELD = 'time_zone';

    /**
     * The time zone a connection names; null when it names none.
     *
     * @param array<string, mixed> $config connection config
     */
    public static function zone(array $config): ?string
    {
        $zone = $config[self::FIELD] ?? null;

        return is_string($zone) && self::isZone(trim($zone)) ? trim($zone) : null;
    }

    /** Whether the text is an IANA name. PHP also takes `+02:00` and `CET` for a zone, which do not name a place. */
    public static function isZone(string $zone): bool
    {
        return in_array($zone, \DateTimeZone::listIdentifiers(), true);
    }

    /**
     * The day (Y-m-d) of a date of Dolibarr that stands for a day.
     *
     * @param string|null $date a UTC time ending in `Z`, or a day as Dolibarr writes it, with or without a time
     * @param string|null $zone where Dolibarr works; null: not known, and the day is right for servers from UTC-11 to UTC+12
     */
    public static function told(?string $date, ?string $zone): ?string
    {
        if (preg_match('/^(\d{4})-(\d\d)-(\d\d)(?:[ T]\d\d:\d\d(?::\d\d)?(?:\.\d+)?(Z|[+-]\d\d:?\d\d)?)?$/D', (string) $date, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        if (($m[4] ?? '') !== 'Z') {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }

        $time = new \DateTimeImmutable((string) $date);

        // Midnight of these servers is between 12:00 UTC of the day before and 11:00 UTC of the day.
        return $zone === null ? gmdate('Y-m-d', $time->getTimestamp() + 43200) : $time->setTimezone(new \DateTimeZone($zone))->format('Y-m-d');
    }

    /** The Unix time to send for a day: 11:30 UTC, or noon where Dolibarr works when 11:30 UTC is another day there. */
    public static function timeFor(string $day, ?string $zone): int
    {
        // Only from 11:00 to before 12:00 UTC is it the same day from UTC-11 to UTC+12; 12:00 is the next day at UTC+12.
        $time = new \DateTimeImmutable($day . ' 11:30:00', new \DateTimeZone('UTC'));

        if ($zone !== null && $time->setTimezone(new \DateTimeZone($zone))->format('Y-m-d') !== $day) {
            $time = new \DateTimeImmutable($day . ' 12:00:00', new \DateTimeZone($zone));
        }

        return $time->getTimestamp();
    }
}
