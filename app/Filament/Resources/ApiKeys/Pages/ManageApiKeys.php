<?php

namespace App\Filament\Resources\ApiKeys\Pages;

use App\Filament\Resources\ApiKeys\ApiKeyResource;
use App\Models\ApiKey;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageApiKeys extends ManageRecords
{
    protected static string $resource = ApiKeyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('invite')
                ->label('Пригласить клиента')
                ->icon(Heroicon::OutlinedEnvelope)
                ->modalHeading('Ссылка-приглашение в кабинет')
                ->modalDescription('По ссылке клиент сразу попадает в свой кабинет: пакетная проверка и API. Пробный период начинается с первого входа.')
                ->schema([
                    TextInput::make('name')->label('Клиент')->required()->maxLength(255),
                    TextInput::make('email')->label('Email')->email()->maxLength(255),
                    TextInput::make('trial_days')->label('Пробный период, дней')->integer()->minValue(1)->maxValue(3650)->default(30)->required(),
                    Textarea::make('notes')->label('Заметки')->rows(2),
                ])
                ->action(function (array $data): void {
                    $key = new ApiKey($data + ['active' => true]);
                    $key->issueSecret(); // секрет API клиент выпустит себе сам в кабинете
                    $link = $key->issueInvite();
                    $key->save();
                    ApiKeyResource::showInvite($link, 'Приглашение для «'.$key->name.'»');
                }),
            CreateAction::make()
                ->label('Выпустить ключ')
                ->color('gray')
                ->using(function (array $data): ApiKey {
                    $key = new ApiKey($data);
                    $plain = $key->issueSecret();
                    $key->save();
                    ApiKeyResource::showSecret($plain, 'Ключ для «'.$key->name.'» создан');

                    return $key;
                })
                ->successNotification(null),
        ];
    }
}
