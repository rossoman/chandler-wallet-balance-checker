<?php

namespace App\Filament\Widgets;

use App\Models\ApiKey;
use App\Models\ApiUsage;
use App\Models\Lookup;
use App\Support\Btc;
use App\Support\Eth;
use App\Support\Snapshot;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class CheckerStats extends StatsOverviewWidget
{
    protected static ?int $sort = -1;

    protected function getStats(): array
    {
        // Сводку по базе пишет `checker build` вместе с индексом.
        $btc = Snapshot::get('bitcoin');
        $eth = Snapshot::get('ethereum');
        $asOf = fn (array $s) => isset($s['file_modified_at'])
            ? ' · на '.\App\Support\LocalTime::format($s['file_modified_at'], 'd.m.Y') : '';

        // «Сегодня» — по московским суткам (в базе время в UTC).
        $today = Lookup::where('created_at', '>=', \App\Support\LocalTime::startOfToday());
        $checks = (clone $today)->count();
        $found = (clone $today)->where('found', true)->count();
        $invalid = (clone $today)->where('valid', false)->count();

        return [
            Stat::make('Bitcoin-адресов в базе', number_format((int) ($btc['rows'] ?? 0), 0, '.', ' '))
                ->description('Σ '.number_format((float) Btc::fromSatoshi((int) ($btc['sum'] ?? 0)), 2, '.', ' ').' BTC'.$asOf($btc)),
            Stat::make('Ethereum-адресов в базе', number_format((int) ($eth['rows'] ?? 0), 0, '.', ' '))
                ->description('Σ '.number_format((float) Eth::fromWei((string) ($eth['sum'] ?? '0')), 2, '.', ' ').' ETH'.$asOf($eth)),
            Stat::make('Проверок сегодня', number_format($checks, 0, '.', ' '))
                ->description("невалидных: {$invalid}; найдено в базе: {$found}"),
            Stat::make('По ключам сегодня', number_format((int) ApiUsage::where('day', now('UTC')->toDateString())->sum('addresses'), 0, '.', ' '))
                ->description('адресов; активных ключей: '.ApiKey::where('active', true)
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count()),
        ];
    }
}
