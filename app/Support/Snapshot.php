<?php

namespace App\Support;

/**
 * Сводка по загруженной базе сети — пишет `checker build` в storage/app/data/<сеть>.json:
 * файл дампа, дата балансов (file_modified_at), число адресов, сумма.
 */
final class Snapshot
{
    public const NETWORKS = ['bitcoin', 'ethereum'];

    /** @var array<string, array{data: array, mtime: int}> */
    private static array $cache = [];

    public static function dir(): string
    {
        return storage_path('app/data');
    }

    public static function path(string $network = 'bitcoin'): string
    {
        return self::dir().'/'.$network.'.json';
    }

    public static function get(string $network = 'bitcoin'): array
    {
        $path = self::path($network);
        clearstatcache(true, $path);
        $mtime = @filemtime($path) ?: 0;

        if (! isset(self::$cache[$network]) || self::$cache[$network]['mtime'] !== $mtime) {
            $raw = $mtime ? @file_get_contents($path) : false;
            self::$cache[$network] = ['data' => $raw ? (json_decode($raw, true) ?: []) : [], 'mtime' => $mtime];
        }

        return self::$cache[$network]['data'];
    }

    public static function asOf(string $network = 'bitcoin'): ?string
    {
        return self::get($network)['file_modified_at'] ?? null;
    }
}
