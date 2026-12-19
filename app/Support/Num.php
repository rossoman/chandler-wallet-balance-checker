<?php

namespace App\Support;

/** Numbers for people, in the visitor's language: 1,234,567 (en) or 1 234 567 (ru). */
final class Num
{
    public static function format(int|float|null $n, int $decimals = 0): string
    {
        return number_format((float) $n, $decimals, '.', app()->getLocale() === 'ru' ? ' ' : ',');
    }
}
