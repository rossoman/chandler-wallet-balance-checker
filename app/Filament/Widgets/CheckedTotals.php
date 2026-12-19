<?php

namespace App\Filament\Widgets;

use App\Models\CheckedWallet;
use App\Support\Btc;
use App\Support\Eth;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Итоги по проверенным кошелькам (каждый адрес считается один раз). */
class CheckedTotals extends StatsOverviewWidget
{
    protected static bool $isDiscovered = false; // только на странице «Кошельки»

    protected function getStats(): array
    {
        $t = CheckedWallet::totals();

        return [
            Stat::make(__('admin.checked_wallets.btc_checked'), number_format($t['bitcoin']['addresses'], 0, '.', ' '))
                ->description(__('admin.checked_wallets.holding', ['amount' => number_format((float) Btc::fromSatoshi((int) $t['bitcoin']['total']), 8, '.', ' ').' BTC'])),
            Stat::make(__('admin.checked_wallets.eth_checked'), number_format($t['ethereum']['addresses'], 0, '.', ' '))
                ->description(__('admin.checked_wallets.holding', ['amount' => Eth::fromWei($t['ethereum']['total']).' ETH'])),
        ];
    }
}
