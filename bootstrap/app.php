<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // За nginx на этом же сервере: берём реальный IP клиента из X-Forwarded-For,
        // иначе лимит запросов был бы общим на всех (все запросы «от 127.0.0.1»).
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        // Вебхук Telegram проверяется своим секретом, CSRF у него нет.
        $middleware->validateCsrfTokens(except: ['telegram/webhook']);
        // Interface language: ?lang=… → `lang` cookie → Accept-Language → APP_LOCALE.
        // The cookie holds only a language code, so it is left unencrypted (readable before EncryptCookies too).
        $middleware->encryptCookies(except: [\App\Http\Middleware\SetLocale::COOKIE]);
        $middleware->web(append: [\App\Http\Middleware\SetLocale::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
