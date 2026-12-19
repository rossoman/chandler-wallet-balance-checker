<?php

namespace App\Filament\Resources\CheckJobs;

use App\Filament\Resources\CheckJobs\Pages\ListCheckJobs;
use App\Models\CheckJob;
use App\Support\Btc;
use App\Support\Eth;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Проверки файлом из кабинетов клиентов. */
class CheckJobResource extends Resource
{
    protected static ?string $model = CheckJob::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentArrowUp;

    protected static ?int $navigationSort = 2;

    protected static bool $isGloballySearchable = false;

    public static function getModelLabel(): string
    {
        return __('admin.check_jobs.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.check_jobs.plural');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('apiKey:id,name'))
            ->defaultSort('id', 'desc')
            ->poll('5s')
            ->columns([
                TextColumn::make('created_at')->label(__('admin.common.when'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('apiKey.name')->label(__('admin.common.client')),
                TextColumn::make('filename')->label(__('admin.check_jobs.file'))->limit(32)
                    ->description(fn (CheckJob $r) => number_format($r->size / 1048576, 1, '.', ' ').' '.__('admin.check_jobs.mb')),
                TextColumn::make('status')->label(__('admin.common.status'))->badge()
                    ->formatStateUsing(fn (string $state, CheckJob $r) => match ($state) {
                        'uploading', 'processing' => __('admin.check_jobs.statuses.running').' · '.round(100 * $r->progress()).'%',
                        'done' => __('admin.check_jobs.statuses.done'),
                        'failed' => __('admin.check_jobs.statuses.failed'),
                        'expired' => __('admin.check_jobs.statuses.expired'),
                        default => $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'done' => 'success', 'failed' => 'danger', 'expired' => 'gray', default => 'info',
                    })
                    ->tooltip(fn (CheckJob $r) => $r->error),
                TextColumn::make('lines')->label(__('admin.check_jobs.checked'))->numeric(thousandsSeparator: ' ')->alignEnd()->sortable(),
                TextColumn::make('found')->label(__('admin.check_jobs.with_balance'))->numeric(thousandsSeparator: ' ')->alignEnd()->sortable(),
                TextColumn::make('btc_sat')->label('BTC')->fontFamily('mono')->alignEnd()
                    ->formatStateUsing(fn ($state) => Btc::short((int) $state)),
                TextColumn::make('eth_wei')->label('ETH')->fontFamily('mono')->alignEnd()
                    ->formatStateUsing(fn ($state) => Eth::short((string) $state)),
                TextColumn::make('duration')->label(__('admin.check_jobs.duration'))->alignEnd()
                    ->state(fn (CheckJob $r) => $r->started_at && $r->finished_at
                        ? gmdate('H:i:s', $r->finished_at->diffInSeconds($r->started_at, true)) : '—'),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('admin.common.status'))->options([
                    'processing' => __('admin.check_jobs.statuses.running'),
                    'done' => __('admin.check_jobs.statuses.done'),
                    'failed' => __('admin.check_jobs.statuses.failed'),
                    'expired' => __('admin.check_jobs.statuses.expired'),
                ]),
                SelectFilter::make('api_key_id')->label(__('admin.common.client'))->relationship('apiKey', 'name')->searchable(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCheckJobs::route('/')];
    }
}
