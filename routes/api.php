<?php

use App\Http\Controllers\Cabinet\JobController;
use App\Http\Middleware\EnsureApiKey;
use Illuminate\Support\Facades\Route;

// Проверка адресов (/api/v1/check…) — в Go; nginx шлёт сюда только /api/v1/jobs.
// Проверка файлом по API-ключу: те же задания, что и в кабинете клиента.
Route::middleware(EnsureApiKey::class)->prefix('v1/jobs')->group(function () {
    Route::get('/', [JobController::class, 'index'])->name('api.jobs.index');
    Route::post('/', [JobController::class, 'store'])->name('api.jobs.store'); // по ключу — без лимитов
    Route::put('/{id}/chunk', [JobController::class, 'chunk'])->whereNumber('id')->name('api.jobs.chunk');
    Route::get('/{id}', [JobController::class, 'show'])->whereNumber('id')->name('api.jobs.show');
    Route::get('/{id}/groups', [JobController::class, 'groups'])->whereNumber('id')->name('api.jobs.groups');
    Route::get('/{id}/result', [JobController::class, 'download'])->whereNumber('id')->name('api.jobs.result');
});
