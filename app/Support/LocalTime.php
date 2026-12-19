<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/** Время для показа людям — в часовом поясе checker.display_tz (по умолчанию UTC). */
final class LocalTime
{
    public static function format(DateTimeInterface|string|null $value, string $format = 'd.m.Y H:i'): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return Carbon::parse($value)->timezone(config('checker.display_tz'))->format($format);
    }

    /** Date in the visitor's language: 04.11.2026 (ru) or 2026-11-04. */
    public static function date(DateTimeInterface|string|null $value): string
    {
        return self::format($value, app()->getLocale() === 'ru' ? 'd.m.Y' : 'Y-m-d');
    }

    /** Date and time in the visitor's language, with the time zone label: 2026-11-04 10:32 UTC. */
    public static function dateTime(DateTimeInterface|string|null $value): string
    {
        $out = self::format($value, app()->getLocale() === 'ru' ? 'd.m.Y H:i' : 'Y-m-d H:i');

        return $out === '' ? '' : $out.' '.self::zone();
    }

    /** Short label of the display time zone (checker.display_tz): UTC, MSK, CET, +03… */
    public static function zone(): string
    {
        return Carbon::now(config('checker.display_tz'))->format('T');
    }

    /** Начало сегодняшних суток по местному времени — в UTC, для запросов к базе. */
    public static function startOfToday(): Carbon
    {
        return Carbon::now(config('checker.display_tz'))->startOfDay()->utc();
    }
}
