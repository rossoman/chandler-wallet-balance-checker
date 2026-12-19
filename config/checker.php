<?php

return [
    // Лимит запросов к API в минуту на IP.
    'api_rate_limit' => (int) env('CHECKER_API_RATE_LIMIT', 120),

    // В каком часовом поясе показывать время в админке, кабинете и на сайте.
    // В базе всё хранится в UTC (так пишут и Laravel, и Go).
    'display_tz' => env('CHECKER_DISPLAY_TZ', 'Europe/Moscow'),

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
