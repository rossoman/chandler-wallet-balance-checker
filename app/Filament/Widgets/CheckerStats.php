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
            ? ' · '.__('admin.stats.as_of', ['date' => \App\Support\LocalTime::format($s['file_modified_at'], 'd.m.Y')]) : '';

        // «Сегодня» — по суткам часового пояса checker.display_tz (в базе время в UTC).
        $today = Lookup::where('created_at', '>=', \App\Support\LocalTime::startOfToday());
        $checks = (clone $today)->count();
        $found = (clone $today)->where('found', true)->count();
        $invalid = (clone $today)->where('valid', false)->count();

        return [
            Stat::make(__('admin.stats.btc_addresses'), number_format((int) ($btc['rows'] ?? 0), 0, '.', ' '))
                ->description('Σ '.number_format((float) Btc::fromSatoshi((int) ($btc['sum'] ?? 0)), 2, '.', ' ').' BTC'.$asOf($btc)),
            Stat::make(__('admin.stats.eth_addresses'), number_format((int) ($eth['rows'] ?? 0), 0, '.', ' '))
                ->description('Σ '.number_format((float) Eth::fromWei((string) ($eth['sum'] ?? '0')), 2, '.', ' ').' ETH'.$asOf($eth)),
            Stat::make(__('admin.stats.checks_today'), number_format($checks, 0, '.', ' '))
                ->description(__('admin.stats.checks_today_description', ['invalid' => $invalid, 'found' => $found])),
            Stat::make(__('admin.stats.keys_today'), number_format((int) ApiUsage::where('day', now('UTC')->toDateString())->sum('addresses'), 0, '.', ' '))
                ->description(__('admin.stats.keys_today_description', ['count' => ApiKey::where('active', true)
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count()])),
        ];
    }
}
