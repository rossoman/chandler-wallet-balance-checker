<?php

return [
    // Лимит запросов к API в минуту на IP.
    'api_rate_limit' => (int) env('CHECKER_API_RATE_LIMIT', 120),

    // Interface languages (code => name shown in the language switcher). The default one is APP_LOCALE;
    // a visitor's choice comes from ?lang=…, the `lang` cookie or Accept-Language (App\Http\Middleware\SetLocale).
    'locales' => ['en' => 'English', 'ru' => 'Русский'],

    // Time zone for times shown in the admin panel, the client dashboard and on the site (any PHP time zone
    // name, e.g. Europe/Moscow). Everything is stored in UTC (both Laravel and Go write UTC).
    'display_tz' => env('CHECKER_DISPLAY_TZ', 'UTC'),

    // Go API на этом же сервере: сайт проверяет адреса через него (база — в его памяти).
    'go_url' => env('CHECKER_GO_URL', 'http://127.0.0.1:8096'),

    // Бинарник Go API — для `php artisan wallets:import` (сборка индекса из дампа).
    // По умолчанию — shared/go/checker относительно релиза (releases/<id> → ../../shared).
    'go_bin' => env('CHECKER_GO_BIN', base_path('../../shared/go/checker')),

    // Проверка файлом в кабинете: максимальный размер файла (по умолчанию 20 ГБ ≈ 400 млн адресов).
    'job_max_bytes' => (int) env('CHECKER_JOB_MAX_BYTES', 20 * 1024 ** 3),

    // Максимум адресов в одном batch-запросе.
    'batch_max' => (int) env('CHECKER_BATCH_MAX', 100),
];
