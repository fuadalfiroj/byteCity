<?php
declare(strict_types=1);

namespace NightWatch\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Timestamp, calendar-date, and millisecond clock utilities fixed to Asia/Dhaka (+06:00).
 */
final class TimeUtil
{
    private static ?DateTimeZone $utcTz = null;
    private static ?DateTimeZone $dhakaTz = null;

    public static function dhakaTz(): DateTimeZone
    {
        return self::$dhakaTz ??= new DateTimeZone('Asia/Dhaka');
    }

    public static function utcTz(): DateTimeZone
    {
        return self::$utcTz ??= new DateTimeZone('UTC');
    }

    /**
     * Current epoch time in whole milliseconds (shared across worker processes).
     */
    public static function nowMs(): int
    {
        return (int)floor(microtime(true) * 1000.0);
    }

    /**
     * Parse strict YYYY-MM-DDTHH:MM:SS+06:00 timestamp into Unix epoch seconds, or null if invalid.
     */
    public static function parseDhakaTimestamp(string $ts): ?int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})\+06:00$/', $ts, $m)) {
            return null;
        }
        $year = (int)$m[1];
        $month = (int)$m[2];
        $day = (int)$m[3];
        $hour = (int)$m[4];
        $minute = (int)$m[5];
        $second = (int)$m[6];

        if (!checkdate($month, $day, $year)) {
            return null;
        }
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $ts, self::dhakaTz());
        if ($dt === false) {
            return null;
        }
        return $dt->getTimestamp();
    }

    /**
     * Validate strict YYYY-MM-DD calendar date.
     */
    public static function isValidDateYmd(string $date): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /**
     * Extract YYYY-MM-DD calendar date from a validated +06:00 timestamp.
     */
    public static function dhakaDate(string $ts): string
    {
        return substr($ts, 0, 10);
    }

    /**
     * Extract YYYY-MM-DDTHH hour bucket from a validated +06:00 timestamp.
     */
    public static function dhakaHourBucket(string $ts): string
    {
        return substr($ts, 0, 13);
    }

    /**
     * Extract hour 0..23 in Dhaka from a validated +06:00 timestamp.
     */
    public static function dhakaHourInt(string $ts): int
    {
        return (int)substr($ts, 11, 2);
    }

    /**
     * Signed calendar day difference ($laterYmd - $earlierYmd) using Dhaka calendar dates.
     */
    public static function calendarDaysDiff(string $laterYmd, string $earlierYmd): int
    {
        $later = DateTimeImmutable::createFromFormat('!Y-m-d', $laterYmd, self::utcTz());
        $earlier = DateTimeImmutable::createFromFormat('!Y-m-d', $earlierYmd, self::utcTz());
        if ($later === false || $earlier === false) {
            return 0;
        }
        return intdiv($later->getTimestamp() - $earlier->getTimestamp(), 86400);
    }
}
