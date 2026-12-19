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
                ->label(__('admin.api_keys.invite_client'))
                ->icon(Heroicon::OutlinedEnvelope)
                ->modalHeading(__('admin.api_keys.invite_heading'))
                ->modalDescription(__('admin.api_keys.invite_description'))
                ->schema([
                    TextInput::make('name')->label(__('admin.common.client'))->required()->maxLength(255),
                    TextInput::make('email')->label(__('admin.common.email'))->email()->maxLength(255),
                    TextInput::make('trial_days')->label(__('admin.api_keys.trial_days'))->integer()->minValue(1)->maxValue(3650)->default(30)->required(),
                    Textarea::make('notes')->label(__('admin.common.notes'))->rows(2),
                ])
                ->action(function (array $data): void {
                    $key = new ApiKey($data + ['active' => true]);
                    $key->issueSecret(); // секрет API клиент выпустит себе сам в кабинете
                    $link = $key->issueInvite();
                    $key->save();
                    ApiKeyResource::showInvite($link, __('admin.api_keys.invite_title', ['name' => $key->name]));
                }),
            CreateAction::make()
                ->label(__('admin.api_keys.issue_key'))
                ->color('gray')
                ->using(function (array $data): ApiKey {
                    $key = new ApiKey($data);
                    $plain = $key->issueSecret();
                    $key->save();
                    ApiKeyResource::showSecret($plain, __('admin.api_keys.issued_title', ['name' => $key->name]));

                    return $key;
                })
                ->successNotification(null),
        ];
    }
}
