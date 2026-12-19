<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Telegram: php artisan telegram:webhook — включить приём сообщений боту (после смены токена или домена).
Artisan::command('telegram:webhook {--delete : Remove the webhook}', function () {
    if ($this->option('delete')) {
        App\Services\Telegram::call('deleteWebhook');
        $this->info(__('Webhook removed.'));

        return;
    }
    $me = App\Services\Telegram::call('getMe')['result'];
    App\Services\Telegram::call('setWebhook', [
        'url' => route('telegram.webhook'),
        'secret_token' => config('services.telegram.webhook_secret'),
        'allowed_updates' => ['message'],
        'drop_pending_updates' => true,
    ]);
    Illuminate\Support\Facades\Cache::forever('telegram:username', $me['username']);
    $info = App\Services\Telegram::call('getWebhookInfo')['result'];
    $this->info(__('Bot @:bot: webhook :url', ['bot' => $me['username'], 'url' => $info['url']]));
})->purpose('Set up the Telegram bot webhook');
