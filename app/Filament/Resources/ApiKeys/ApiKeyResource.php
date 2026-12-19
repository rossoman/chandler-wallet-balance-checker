<?php

namespace App\Filament\Resources\ApiKeys;

use App\Filament\Resources\ApiKeys\Pages\ManageApiKeys;
use App\Models\ApiKey;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ApiKeyResource extends Resource
{
    protected static ?string $model = ApiKey::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 3;

    public static function getModelLabel(): string
    {
        return __('admin.api_keys.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.api_keys.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('admin.common.client'))->required()->maxLength(255),
            TextInput::make('email')->label(__('admin.common.email'))->email()->maxLength(255),
            DateTimePicker::make('expires_at')->label(__('admin.api_keys.expires_at'))
                ->helperText(__('admin.api_keys.expires_at_help'))
                ->seconds(false),
            Toggle::make('active')->label(__('admin.api_keys.active'))->default(true)->inline(false),
            Textarea::make('notes')->label(__('admin.common.notes'))->rows(2)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $monthStart = now('UTC')->startOfMonth()->toDateString();
        $today = now('UTC')->toDateString();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->withSum(['usage as month_addresses' => fn ($q) => $q->where('day', '>=', $monthStart)], 'addresses')
                ->withSum(['usage as today_addresses' => fn ($q) => $q->where('day', $today)], 'addresses')
                ->withSum('usage as total_addresses', 'addresses')
                ->withSum(['checkedWallets as checked_btc' => fn ($q) => $q->where('network', 'bitcoin')], 'balance')
                ->withSum(['checkedWallets as checked_eth' => fn ($q) => $q->where('network', 'ethereum')], 'balance'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label(__('admin.common.client'))->searchable()
                    ->description(fn (ApiKey $record) => $record->email),
                TextColumn::make('key_prefix')->label(__('admin.common.key'))->fontFamily('mono')
                    ->formatStateUsing(fn (string $state) => $state.'…'),
                TextColumn::make('status')->label(__('admin.common.status'))->badge()
                    ->state(fn (ApiKey $record) => match (true) {
                        ! $record->active => 'disabled',
                        $record->invite_hash !== null && $record->activated_at === null => 'invited',
                        $record->expires_at?->isPast() => 'expired',
                        $record->isTrial() => 'trial',
                        default => 'active',
                    })
                    ->formatStateUsing(fn (string $state) => __('admin.api_keys.statuses.'.$state))
                    ->color(fn (string $state) => match ($state) {
                        'active' => 'success',
                        'trial', 'invited' => 'info',
                        'expired' => 'warning',
                        default => 'danger',
                    }),
                ToggleColumn::make('active')->label(__('admin.api_keys.enabled')),
                TextColumn::make('expires_at')->label(__('admin.api_keys.expires_at'))->dateTime('d.m.Y H:i')->sortable()
                    ->placeholder(__('admin.api_keys.no_expiry')),
                TextColumn::make('today_addresses')->label(__('admin.api_keys.today'))->numeric(thousandsSeparator: ' ')->placeholder('0')->alignEnd(),
                TextColumn::make('month_addresses')->label(__('admin.api_keys.this_month'))->numeric(thousandsSeparator: ' ')->placeholder('0')->alignEnd(),
                TextColumn::make('total_addresses')->label(__('admin.api_keys.total'))->numeric(thousandsSeparator: ' ')->placeholder('0')->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('checked_btc')->label(__('admin.api_keys.checked_btc'))->fontFamily('mono')->alignEnd()
                    ->formatStateUsing(fn ($state) => \App\Support\Btc::fromSatoshi((int) $state))->placeholder('0'),
                TextColumn::make('checked_eth')->label(__('admin.api_keys.checked_eth'))->fontFamily('mono')->alignEnd()
                    ->formatStateUsing(fn ($state) => \App\Support\Eth::fromWei((string) $state))->placeholder('0')
                    ->toggleable(),
                TextColumn::make('last_used_at')->label(__('admin.api_keys.last_used'))->since()->sortable()->placeholder('—'),
            ])
            ->filters([
                TernaryFilter::make('active')->label(__('admin.api_keys.active')),
            ])
            ->recordActions([
                Action::make('invite')
                    ->label(__('admin.api_keys.link'))
                    ->icon(Heroicon::OutlinedLink)
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.api_keys.link_heading'))
                    ->modalDescription(__('admin.api_keys.link_description'))
                    ->action(function (ApiKey $record) {
                        $link = $record->issueInvite();
                        $record->save();
                        static::showInvite($link, __('admin.api_keys.link_title', ['name' => $record->name]));
                    }),
                Action::make('reissue')
                    ->label(__('admin.api_keys.reissue'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription(__('admin.api_keys.reissue_description'))
                    ->action(function (ApiKey $record) {
                        $plain = $record->issueSecret();
                        $record->save();
                        static::showSecret($plain, __('admin.api_keys.reissue_title', ['name' => $record->name]));
                    }),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /** Ключ показывается один раз: в базе хранится только его хэш. */
    public static function showSecret(string $plain, string $title): void
    {
        Notification::make()
            ->title($title)
            ->body(e(__('admin.api_keys.secret_copy_now')).'<br><br><code style="user-select:all;word-break:break-all">'
                .e($plain).'</code><br><br>'.e(__('admin.api_keys.secret_header')).' <code>X-API-Key: …</code>')
            ->success()
            ->persistent()
            ->send();
    }

    /** Ссылка показывается один раз: в базе хранится только её хэш. */
    public static function showInvite(string $link, string $title): void
    {
        Notification::make()
            ->title($title)
            ->body(e(__('admin.api_keys.invite_body')).'<br><br>'
                .'<code style="user-select:all;word-break:break-all">'.e($link).'</code>')
            ->success()
            ->persistent()
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageApiKeys::route('/'),
        ];
    }
}
