<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Bot API: только то, что нужно Laravel (настройка вебхука, имя бота). Уведомления шлёт Go. */
class Telegram
{
    public static function configured(): bool
    {
        return (string) config('services.telegram.token') !== '' && (string) config('services.telegram.webhook_secret') !== '';
    }

    /** @return array<string, mixed> */
    public static function call(string $method, array $params = []): array
    {
        $token = (string) config('services.telegram.token');
        if ($token === '') {
            throw new RuntimeException(__('TELEGRAM_BOT_TOKEN is not set.'));
        }
        $res = Http::timeout(15)->asJson()->post("https://api.telegram.org/bot{$token}/{$method}", $params)->json();
        if (! is_array($res) || ! ($res['ok'] ?? false)) {
            throw new RuntimeException("Telegram {$method}: ".($res['description'] ?? __('no response')));
        }

        return $res;
    }

    /** Имя бота для ссылки t.me/<имя>?start=…; без настройки — спрашиваем у Telegram один раз. */
    public static function username(): ?string
    {
        $name = ltrim((string) config('services.telegram.username'), '@');
        if ($name !== '' || ! self::configured()) {
            return $name !== '' ? $name : null;
        }

        return Cache::rememberForever('telegram:username', fn () => self::call('getMe')['result']['username'] ?? null);
    }
}
