<?php

// Тексты админ-панели (Filament). Английский вариант — lang/en/admin.php.
return [
    'common' => [
        'when' => 'Когда',
        'address' => 'Адрес',
        'network' => 'Сеть',
        'balance' => 'Баланс',
        'client' => 'Клиент',
        'key' => 'Ключ',
        'status' => 'Статус',
        'email' => 'Email',
        'notes' => 'Заметки',
        'in_database' => 'В базе',
        'found_in_database' => 'Найден в базе',
        'no_key' => 'без ключа',
    ],

    'language' => [
        'en' => 'English',
        'ru' => 'Русский',
    ],

    'api_keys' => [
        'model' => 'API-ключ',
        'plural' => 'API-ключи',

        'expires_at' => 'Оплачено до',
        'expires_at_help' => 'Пусто — бессрочно. После этой даты доступ (кабинет и API) перестаёт работать. У пробного периода дата ставится сама при первом входе.',
        'active' => 'Активен',
        'enabled' => 'Вкл.',
        'no_expiry' => 'бессрочно',
        'today' => 'Сегодня',
        'this_month' => 'За месяц',
        'total' => 'Всего',
        'checked_btc' => 'Проверено, BTC',
        'checked_eth' => 'Проверено, ETH',
        'last_used' => 'Последний запрос',

        'statuses' => [
            'disabled' => 'Отключён',
            'invited' => 'Приглашён',
            'expired' => 'Истёк',
            'trial' => 'Пробный',
            'active' => 'Работает',
        ],

        'link' => 'Ссылка',
        'link_heading' => 'Новая ссылка в кабинет',
        'link_description' => 'Будет создана новая ссылка-приглашение; прежняя (если была) перестанет работать.',
        'link_title' => 'Ссылка для «:name»',

        'reissue' => 'Перевыпустить',
        'reissue_description' => 'Старый ключ перестанет работать в течение нескольких секунд. Новый будет показан один раз.',
        'reissue_title' => 'Новый ключ для «:name»',

        'secret_copy_now' => 'Скопируйте сейчас — повторно его не показать:',
        'secret_header' => 'Заголовок запроса:',
        'invite_body' => 'Отправьте клиенту — по ней он сразу попадает в кабинет. Повторно эту ссылку не показать:',

        'invite_client' => 'Пригласить клиента',
        'invite_heading' => 'Ссылка-приглашение в кабинет',
        'invite_description' => 'По ссылке клиент сразу попадает в свой кабинет: пакетная проверка и API. Пробный период начинается с первого входа.',
        'trial_days' => 'Пробный период, дней',
        'invite_title' => 'Приглашение для «:name»',

        'issue_key' => 'Выпустить ключ',
        'issued_title' => 'Ключ для «:name» создан',
    ],

    'check_jobs' => [
        'model' => 'проверка файлом',
        'plural' => 'проверки файлом',

        'file' => 'Файл',
        'mb' => 'МБ',
        'checked' => 'Проверено',
        'with_balance' => 'С балансом',
        'duration' => 'Время',

        'statuses' => [
            'running' => 'идёт',
            'done' => 'готово',
            'failed' => 'ошибка',
            'expired' => 'удалено',
        ],
    ],

    'checked_wallets' => [
        'model' => 'кошелёк',
        'plural' => 'кошельки',

        'checks' => 'Проверок',
        'last_checked' => 'Последняя проверка',
        'first_checked' => 'Первая',

        'btc_checked' => 'Проверено BTC-кошельков',
        'eth_checked' => 'Проверено ETH-кошельков',
        'holding' => 'на них :amount',
    ],

    'lookups' => [
        'model' => 'проверка',
        'plural' => 'журнал проверок',

        'valid' => 'Валиден',
        'type' => 'Тип',
        'source' => 'Откуда',
        'source_filter' => 'Источник',
        'sources' => [
            'web' => 'Сайт',
            'api' => 'API',
        ],
    ],

    'stats' => [
        'btc_addresses' => 'Bitcoin-адресов в базе',
        'eth_addresses' => 'Ethereum-адресов в базе',
        'as_of' => 'на :date',
        'checks_today' => 'Проверок сегодня',
        'checks_today_description' => 'невалидных: :invalid; найдено в базе: :found',
        'keys_today' => 'По ключам сегодня',
        'keys_today_description' => 'адресов; активных ключей: :count',
    ],
];
