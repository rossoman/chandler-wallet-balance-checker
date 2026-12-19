<?php

namespace App\Providers\Filament;

use App\Http\Middleware\SetLocale;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('Wallet Checker')
            ->login()
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                SetLocale::class, // язык интерфейса: ?lang=en|ru → cookie → Accept-Language
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // Тот же язык и в запросах Livewire (/livewire/update), иначе таблицы и модалки перерисуются на языке по умолчанию.
            ->persistentMiddleware([SetLocale::class])
            ->userMenuItems([
                // Относительная ссылка: остаёмся на той же странице, SetLocale запоминает выбор в cookie.
                Action::make('lang_en')->label(fn () => __('admin.language.en'))->icon('heroicon-o-language')
                    ->url('?lang=en')->visible(fn () => app()->getLocale() !== 'en'),
                Action::make('lang_ru')->label(fn () => __('admin.language.ru'))->icon('heroicon-o-language')
                    ->url('?lang=ru')->visible(fn () => app()->getLocale() !== 'ru'),
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
