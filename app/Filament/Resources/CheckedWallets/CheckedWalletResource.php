<?php

namespace App\Filament\Resources\CheckedWallets;

use App\Filament\Resources\CheckedWallets\Pages\ListCheckedWallets;
use App\Models\CheckedWallet;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Кошельки, которые проверяли клиенты (а не вся база — она в Go). */
class CheckedWalletResource extends Resource
{
    protected static ?string $model = CheckedWallet::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static ?int $navigationSort = 1;

    protected static bool $isGloballySearchable = false;

    public static function getModelLabel(): string
    {
        return __('admin.checked_wallets.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.checked_wallets.plural');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('apiKey:id,name'))
            ->defaultSort('last_checked_at', 'desc')
            ->paginationMode(PaginationMode::Simple)
            ->columns([
                TextColumn::make('network')->label(__('admin.common.network'))->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'ethereum' ? 'ETH' : 'BTC')
                    ->color(fn (string $state) => $state === 'ethereum' ? 'info' : 'warning'),
                TextColumn::make('address')->label(__('admin.common.address'))->fontFamily('mono')->copyable()->limit(46)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('address', 'like', addcslashes(trim($search), '%_\\').'%')),
                TextColumn::make('balance')->label(__('admin.common.balance'))->fontFamily('mono')->alignEnd()->sortable()
                    ->formatStateUsing(fn ($state, CheckedWallet $record) => CheckedWallet::formatBalance($record->network, $state)),
                IconColumn::make('found')->label(__('admin.common.in_database'))->boolean(),
                TextColumn::make('apiKey.name')->label(__('admin.common.client'))->placeholder(__('admin.common.no_key')),
                TextColumn::make('checks')->label(__('admin.checked_wallets.checks'))->numeric(thousandsSeparator: ' ')->alignEnd()->sortable(),
                TextColumn::make('last_checked_at')->label(__('admin.checked_wallets.last_checked'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('first_checked_at')->label(__('admin.checked_wallets.first_checked'))->dateTime('d.m.Y H:i')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('network')->label(__('admin.common.network'))->options(['bitcoin' => 'Bitcoin', 'ethereum' => 'Ethereum']),
                SelectFilter::make('api_key_id')->label(__('admin.common.client'))->relationship('apiKey', 'name')->searchable(),
                TernaryFilter::make('found')->label(__('admin.common.found_in_database')),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCheckedWallets::route('/')];
    }
}
