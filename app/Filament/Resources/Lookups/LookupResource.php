<?php

namespace App\Filament\Resources\Lookups;

use App\Filament\Resources\Lookups\Pages\ManageLookups;
use App\Models\Lookup;
use App\Support\Btc;
use App\Support\Eth;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LookupResource extends Resource
{
    protected static ?string $model = Lookup::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static ?string $recordTitleAttribute = 'address';

    protected static ?int $navigationSort = 2;

    protected static bool $isGloballySearchable = false;

    public static function getModelLabel(): string
    {
        return __('admin.lookups.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.lookups.plural');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('apiKey:id,name'))
            ->paginationMode(PaginationMode::Simple)
            ->columns([
                TextColumn::make('created_at')->label(__('admin.common.when'))->dateTime('d.m.Y H:i:s')->sortable(),
                TextColumn::make('address')->label(__('admin.common.address'))->fontFamily('mono')->copyable()->limit(48)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('address', 'like', addcslashes($search, '%_\\').'%')),
                IconColumn::make('valid')->label(__('admin.lookups.valid'))->boolean(),
                TextColumn::make('type')->label(__('admin.lookups.type'))->badge()->formatStateUsing(fn ($state) => strtoupper($state)),
                IconColumn::make('found')->label(__('admin.common.in_database'))->boolean(),
                TextColumn::make('network')->label(__('admin.common.network'))->badge()->placeholder('—')
                    ->formatStateUsing(fn (?string $state) => match ($state) { 'ethereum' => 'ETH', 'bitcoin' => 'BTC', default => $state }),
                TextColumn::make('balance')->label(__('admin.common.balance'))->fontFamily('mono')->alignEnd()
                    ->formatStateUsing(fn ($state, $record) => $state === null ? '—'
                        : ($record->network === 'ethereum' ? Eth::fromWei((string) $state).' ETH' : Btc::fromSatoshi((int) $state).' BTC')),
                TextColumn::make('apiKey.name')->label(__('admin.common.key'))->placeholder(__('admin.common.no_key'))->toggleable(),
                TextColumn::make('source')->label(__('admin.lookups.source'))->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) { 'web' => __('admin.lookups.sources.web'), 'api' => __('admin.lookups.sources.api'), default => $state })
                    ->color(fn (string $state) => $state === 'api' ? 'info' : 'gray'),
                TextColumn::make('ip')->label('IP')->fontFamily('mono')->toggleable(),
            ])
            ->filters([
                TernaryFilter::make('valid')->label(__('admin.lookups.valid')),
                TernaryFilter::make('found')->label(__('admin.common.found_in_database')),
                SelectFilter::make('network')->label(__('admin.common.network'))->options(['bitcoin' => 'Bitcoin', 'ethereum' => 'Ethereum']),
                SelectFilter::make('source')->label(__('admin.lookups.source_filter'))->options(['web' => __('admin.lookups.sources.web'), 'api' => __('admin.lookups.sources.api')]),
                SelectFilter::make('api_key_id')->label(__('admin.common.key'))->relationship('apiKey', 'name')->searchable(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLookups::route('/'),
        ];
    }
}
