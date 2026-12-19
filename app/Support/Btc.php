<?php

namespace App\Support;

final class Btc
{
    /** Сатоши -> строка BTC без потери точности (без float). */
    public static function fromSatoshi(int $sat): string
    {
        $whole = intdiv($sat, 100_000_000);
        $frac = str_pad((string) ($sat % 100_000_000), 8, '0', STR_PAD_LEFT);

        return $whole.'.'.$frac;
    }

    /** Для итогов: без хвостовых нулей (точно, без округления): 1.50000000 → 1.5, 0 → 0. */
    public static function short(int $sat): string
    {
        return rtrim(rtrim(self::fromSatoshi($sat), '0'), '.');
    }
}
