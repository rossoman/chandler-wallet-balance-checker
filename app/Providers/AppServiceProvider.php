<?php

namespace App\Providers;

use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Админка показывает время в поясе checker.display_tz (DateTimePicker сам переводит ввод обратно в UTC).
        FilamentTimezone::set(config('checker.display_tz'));

        RateLimiter::for('checker-api', fn (Request $request) => Limit::perMinute(config('checker.api_rate_limit'))
            ->by($request->ip()));

        RateLimiter::for('checker-web', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        // Кабинет: платный клиент — без ограничений; пробный — 60 действий в минуту.
        RateLimiter::for('cabinet', function (Request $request) {
            $client = $request->attributes->get('client');

            return $client && ! $client->isTrial() ? Limit::none() : Limit::perMinute(60)->by('cabinet:'.($client?->id ?? $request->ip()));
        });
    }
}
