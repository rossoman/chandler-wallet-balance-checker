<?php

// Admin panel (Filament) strings. Russian counterpart: lang/ru/admin.php.
return [
    'common' => [
        'when' => 'Time',
        'address' => 'Address',
        'network' => 'Network',
        'balance' => 'Balance',
        'client' => 'Client',
        'key' => 'Key',
        'status' => 'Status',
        'email' => 'Email',
        'notes' => 'Notes',
        'in_database' => 'In database',
        'found_in_database' => 'Found in database',
        'no_key' => 'no key',
    ],

    'language' => [
        'en' => 'English',
        'ru' => 'Русский',
    ],

    'api_keys' => [
        'model' => 'API key',
        'plural' => 'API keys',

        'expires_at' => 'Paid until',
        'expires_at_help' => 'Leave empty for no expiry. After this date, access to the dashboard and the API stops. For trials, the date is set automatically on first sign-in.',
        'active' => 'Active',
        'enabled' => 'On',
        'no_expiry' => 'never expires',
        'today' => 'Today',
        'this_month' => 'This month',
        'total' => 'Total',
        'checked_btc' => 'Checked, BTC',
        'checked_eth' => 'Checked, ETH',
        'last_used' => 'Last request',

        'statuses' => [
            'disabled' => 'Disabled',
            'invited' => 'Invited',
            'expired' => 'Expired',
            'trial' => 'Trial',
            'active' => 'Active',
        ],

        'link' => 'Link',
        'link_heading' => 'New dashboard link',
        'link_description' => 'A new invite link will be generated. The previous one, if any, will stop working.',
        'link_title' => 'Link for “:name”',

        'reissue' => 'Reissue',
        'reissue_description' => 'The old key will stop working within a few seconds. The new one is shown only once.',
        'reissue_title' => 'New key for “:name”',

        'secret_copy_now' => 'Copy it now — it won’t be shown again:',
        'secret_header' => 'Request header:',
        'invite_body' => 'Send this to the client — it takes them straight to their dashboard. The link won’t be shown again:',

        'invite_client' => 'Invite client',
        'invite_heading' => 'Dashboard invite link',
        'invite_description' => 'The link takes the client straight to their dashboard, with batch checks and API access. The trial starts on first sign-in.',
        'trial_days' => 'Trial period, days',
        'invite_title' => 'Invite for “:name”',

        'issue_key' => 'Issue key',
        'issued_title' => 'Key for “:name” created',
    ],

    'check_jobs' => [
        'model' => 'file check',
        'plural' => 'file checks',

        'file' => 'File',
        'mb' => 'MB',
        'checked' => 'Checked',
        'with_balance' => 'With balance',
        'duration' => 'Duration',

        'statuses' => [
            'running' => 'running',
            'done' => 'done',
            'failed' => 'failed',
            'expired' => 'deleted',
        ],
    ],

    'checked_wallets' => [
        'model' => 'wallet',
        'plural' => 'wallets',

        'checks' => 'Checks',
        'last_checked' => 'Last checked',
        'first_checked' => 'First checked',

        'btc_checked' => 'BTC wallets checked',
        'eth_checked' => 'ETH wallets checked',
        'holding' => 'holding :amount',
    ],

    'lookups' => [
        'model' => 'lookup',
        'plural' => 'lookup log',

        'valid' => 'Valid',
        'type' => 'Type',
        'source' => 'Source',
        'source_filter' => 'Source',
        'sources' => [
            'web' => 'Website',
            'api' => 'API',
        ],
    ],

    'stats' => [
        'btc_addresses' => 'Bitcoin addresses in database',
        'eth_addresses' => 'Ethereum addresses in database',
        'as_of' => 'as of :date',
        'checks_today' => 'Checks today',
        'checks_today_description' => 'invalid: :invalid; found in database: :found',
        'keys_today' => 'Via API keys today',
        'keys_today_description' => 'addresses; active keys: :count',
    ],
];
