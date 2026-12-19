<?php

namespace App\Filament\Resources\CheckedWallets\Pages;

use App\Filament\Resources\CheckedWallets\CheckedWalletResource;
use App\Filament\Widgets\CheckedTotals;
use Filament\Resources\Pages\ListRecords;

class ListCheckedWallets extends ListRecords
{
    protected static string $resource = CheckedWalletResource::class;

    protected function getHeaderWidgets(): array
    {
        return [CheckedTotals::class];
    }
}
