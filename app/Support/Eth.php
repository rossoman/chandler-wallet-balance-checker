<?php

namespace App\Support;

final class Eth
{
    /** wei (десятичная строка) → ETH строкой, 18 знаков, без float. */
    public static function fromWei(string $wei): string
    {
        $wei = ltrim($wei, '0') ?: '0';
        $wei = str_pad($wei, 19, '0', STR_PAD_LEFT);

        return substr($wei, 0, -18).'.'.substr($wei, -18);
    }

    /** Для итогов: без хвостовых нулей (точно, без округления): 1.50000000 → 1.5, 0 → 0. */
    public static function short(string $wei): string
    {
        return rtrim(rtrim(self::fromWei($wei), '0'), '.');
    }
}
