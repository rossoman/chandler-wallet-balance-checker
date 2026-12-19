<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/** Время для показа людям — в часовом поясе checker.display_tz (по умолчанию Москва). */
final class LocalTime
{
    public static function format(DateTimeInterface|string|null $value, string $format = 'd.m.Y H:i'): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return Carbon::parse($value)->timezone(config('checker.display_tz'))->format($format);
    }

    /** Начало сегодняшних суток по местному времени — в UTC, для запросов к базе. */
    public static function startOfToday(): Carbon
    {
        return Carbon::now(config('checker.display_tz'))->startOfDay()->utc();
    }
}
