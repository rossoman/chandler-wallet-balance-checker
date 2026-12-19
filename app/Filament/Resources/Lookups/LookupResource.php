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

    protected static ?string $modelLabel = 'проверка';

    protected static ?string $pluralModelLabel = 'журнал проверок';

    protected static ?int $navigationSort = 2;

    protected static bool $isGloballySearchable = false;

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
                TextColumn::make('created_at')->label('Когда')->dateTime('d.m.Y H:i:s')->sortable(),
                TextColumn::make('address')->label('Адрес')->fontFamily('mono')->copyable()->limit(48)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('address', 'like', addcslashes($search, '%_\\').'%')),
                IconColumn::make('valid')->label('Валиден')->boolean(),
                TextColumn::make('type')->label('Тип')->badge()->formatStateUsing(fn ($state) => strtoupper($state)),
                IconColumn::make('found')->label('В базе')->boolean(),
                TextColumn::make('network')->label('Сеть')->badge()->placeholder('—')
                    ->formatStateUsing(fn (?string $state) => match ($state) { 'ethereum' => 'ETH', 'bitcoin' => 'BTC', default => $state }),
                TextColumn::make('balance')->label('Баланс')->fontFamily('mono')->alignEnd()
                    ->formatStateUsing(fn ($state, $record) => $state === null ? '—'
                        : ($record->network === 'ethereum' ? Eth::fromWei((string) $state).' ETH' : Btc::fromSatoshi((int) $state).' BTC')),
                TextColumn::make('apiKey.name')->label('Ключ')->placeholder('без ключа')->toggleable(),
                TextColumn::make('source')->label('Откуда')->badge()
                    ->color(fn (string $state) => $state === 'api' ? 'info' : 'gray'),
                TextColumn::make('ip')->label('IP')->fontFamily('mono')->toggleable(),
            ])
            ->filters([
                TernaryFilter::make('valid')->label('Валиден'),
                TernaryFilter::make('found')->label('Найден в базе'),
                SelectFilter::make('network')->label('Сеть')->options(['bitcoin' => 'Bitcoin', 'ethereum' => 'Ethereum']),
                SelectFilter::make('source')->label('Источник')->options(['web' => 'Сайт', 'api' => 'API']),
                SelectFilter::make('api_key_id')->label('Ключ')->relationship('apiKey', 'name')->searchable(),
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
