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

    protected static ?string $modelLabel = 'API-ключ';

    protected static ?string $pluralModelLabel = 'API-ключи';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Клиент')->required()->maxLength(255),
            TextInput::make('email')->label('Email')->email()->maxLength(255),
            DateTimePicker::make('expires_at')->label('Оплачено до')
                ->helperText('Пусто — бессрочно. После этой даты доступ (кабинет и API) перестаёт работать. У пробного периода дата ставится сама при первом входе.')
                ->seconds(false),
            Toggle::make('active')->label('Активен')->default(true)->inline(false),
            Textarea::make('notes')->label('Заметки')->rows(2)->columnSpanFull(),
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
                TextColumn::make('name')->label('Клиент')->searchable()
                    ->description(fn (ApiKey $record) => $record->email),
                TextColumn::make('key_prefix')->label('Ключ')->fontFamily('mono')
                    ->formatStateUsing(fn (string $state) => $state.'…'),
                TextColumn::make('status')->label('Статус')->badge()
                    ->state(fn (ApiKey $record) => match (true) {
                        ! $record->active => 'Отключён',
                        $record->invite_hash !== null && $record->activated_at === null => 'Приглашён',
                        $record->expires_at?->isPast() => 'Истёк',
                        $record->isTrial() => 'Пробный',
                        default => 'Работает',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'Работает' => 'success',
                        'Пробный', 'Приглашён' => 'info',
                        'Истёк' => 'warning',
                        default => 'danger',
                    }),
                ToggleColumn::make('active')->label('Вкл.'),
                TextColumn::make('expires_at')->label('Оплачено до')->dateTime('d.m.Y H:i')->sortable()
                    ->placeholder('бессрочно'),
                TextColumn::make('today_addresses')->label('Сегодня')->numeric(thousandsSeparator: ' ')->placeholder('0')->alignEnd(),
                TextColumn::make('month_addresses')->label('За месяц')->numeric(thousandsSeparator: ' ')->placeholder('0')->alignEnd(),
                TextColumn::make('total_addresses')->label('Всего')->numeric(thousandsSeparator: ' ')->placeholder('0')->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('checked_btc')->label('Проверено, BTC')->fontFamily('mono')->alignEnd()
                    ->formatStateUsing(fn ($state) => \App\Support\Btc::fromSatoshi((int) $state))->placeholder('0'),
                TextColumn::make('checked_eth')->label('Проверено, ETH')->fontFamily('mono')->alignEnd()
                    ->formatStateUsing(fn ($state) => \App\Support\Eth::fromWei((string) $state))->placeholder('0')
                    ->toggleable(),
                TextColumn::make('last_used_at')->label('Последний запрос')->since()->sortable()->placeholder('—'),
            ])
            ->filters([
                TernaryFilter::make('active')->label('Активен'),
            ])
            ->recordActions([
                Action::make('invite')
                    ->label('Ссылка')
                    ->icon(Heroicon::OutlinedLink)
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalHeading('Новая ссылка в кабинет')
                    ->modalDescription('Будет создана новая ссылка-приглашение; прежняя (если была) перестанет работать.')
                    ->action(function (ApiKey $record) {
                        $link = $record->issueInvite();
                        $record->save();
                        static::showInvite($link, 'Ссылка для «'.$record->name.'»');
                    }),
                Action::make('reissue')
                    ->label('Перевыпустить')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('Старый ключ перестанет работать в течение нескольких секунд. Новый будет показан один раз.')
                    ->action(function (ApiKey $record) {
                        $plain = $record->issueSecret();
                        $record->save();
                        static::showSecret($plain, 'Новый ключ для «'.$record->name.'»');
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
            ->body('Скопируйте сейчас — повторно его не показать:<br><br><code style="user-select:all;word-break:break-all">'
                .e($plain).'</code><br><br>Заголовок запроса: <code>X-API-Key: …</code>')
            ->success()
            ->persistent()
            ->send();
    }

    /** Ссылка показывается один раз: в базе хранится только её хэш. */
    public static function showInvite(string $link, string $title): void
    {
        Notification::make()
            ->title($title)
            ->body('Отправьте клиенту — по ней он сразу попадает в кабинет. Повторно эту ссылку не показать:<br><br>'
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
