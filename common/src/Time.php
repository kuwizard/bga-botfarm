<?php

declare(strict_types=1);

namespace Botfarm\Common;

/**
 * The one time format of the farm, on the wire and in the DB: UTC ISO-8601 with `Z`, to the
 * second (`2026-12-05T12:01:10Z`). It sorts as text, so SQLite compares it directly.
 */
final class Time
{
    private const string FORMAT = 'Y-m-d\TH:i:s\Z';

    public static function format(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }

    /** @throws \InvalidArgumentException when not exactly in that format */
    public static function parse(string $time): \DateTimeImmutable
    {
        $parsed = \DateTimeImmutable::createFromFormat('!' . self::FORMAT, $time, new \DateTimeZone('UTC'));
        // Also refuses overflowing dates such as 2026-02-30, which createFromFormat would roll over
        if ($parsed === false || $parsed->format(self::FORMAT) !== $time) {
            throw new \InvalidArgumentException("Not a UTC time like 2026-12-05T12:01:10Z: \"{$time}\"");
        }

        return $parsed;
    }

    /** `45 s`, `3 min`, `2 h 5 min` */
    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return "{$seconds} s";
        }
        $minutes = intdiv($seconds, 60);

        return $minutes < 60 ? "{$minutes} min" : intdiv($minutes, 60) . ' h ' . $minutes % 60 . ' min';
    }

    public static function isValid(string $time): bool
    {
        try {
            self::parse($time);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }
}
