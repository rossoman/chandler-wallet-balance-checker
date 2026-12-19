<?php

use App\Http\Controllers\Cabinet\CabinetController;
use App\Http\Controllers\Cabinet\InviteController;
use App\Http\Controllers\Cabinet\JobController;
use App\Http\Controllers\Cabinet\TelegramController;
use App\Http\Controllers\CheckPageController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\EnsureClient;
use Illuminate\Support\Facades\Route;

Route::get('/', CheckPageController::class)->name('home')->middleware('throttle:checker-web');
Route::view('/docs', 'docs')->name('docs');
Route::post('/telegram/webhook', TelegramWebhookController::class)->name('telegram.webhook')->middleware('throttle:600,1');

// Кабинет клиента: вход по ссылке-приглашению из админки.
Route::get('/invite/{token}', [InviteController::class, 'show'])->name('invite')
    ->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:30,1');
Route::post('/invite/{token}', [InviteController::class, 'enter'])->name('invite.enter')
    ->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:20,1');

Route::middleware(EnsureClient::class)->prefix('cabinet')->group(function () {
    Route::get('/', [CabinetController::class, 'index'])->name('cabinet');
    Route::post('/check', [CabinetController::class, 'check'])->name('cabinet.check')->middleware('throttle:cabinet');
    Route::post('/api-key', [CabinetController::class, 'issueKey'])->name('cabinet.key')->middleware('throttle:10,1');
    Route::post('/logout', [CabinetController::class, 'logout'])->name('cabinet.logout');

    // Проверка файлом: создание, части с докачкой, статус, скачивание адресов с балансом.
    Route::post('/jobs', [JobController::class, 'store'])->name('cabinet.jobs.store')->middleware('throttle:cabinet');
    Route::put('/jobs/{id}/chunk', [JobController::class, 'chunk'])->whereNumber('id')->name('cabinet.jobs.chunk');
    Route::get('/jobs/{id}', [JobController::class, 'show'])->whereNumber('id')->name('cabinet.jobs.show');
    // Уведомления в Telegram.
    Route::post('/telegram', [TelegramController::class, 'link'])->name('cabinet.telegram.link')->middleware('throttle:20,1');
    Route::patch('/telegram/{id}', [TelegramController::class, 'update'])->whereNumber('id')->name('cabinet.telegram.update');
    Route::delete('/telegram/{id}', [TelegramController::class, 'destroy'])->whereNumber('id')->name('cabinet.telegram.destroy');

    Route::get('/jobs/{id}/found.csv.gz', [JobController::class, 'download'])->whereNumber('id')->name('cabinet.jobs.download');
});
