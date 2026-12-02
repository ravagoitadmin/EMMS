<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
        'spreadsheet_id' => env('GOOGLE_SPREADSHEET_ID'),

        // The "equipments" tab of that spreadsheet is kept up to date from EMS (equipments:sync-sheet):
        // existing rows only, never added or deleted. Off until EQUIPMENT_SHEET_SYNC_ENABLED=true.
        'equipment_sheet' => [
            'enabled' => (bool) env('EQUIPMENT_SHEET_SYNC_ENABLED', false),
            'tab' => env('EQUIPMENT_SHEET_TAB', 'equipments'),
            'types_tab' => env('EQUIPMENT_SHEET_TYPES_TAB', 'asset_types'),
            // How often the scheduler checks (1 to 60 minutes). A check costs one database query when EMS has not changed.
            'every_minutes' => max(1, min(60, (int) env('EQUIPMENT_SHEET_SYNC_MINUTES', 1))),
            // Even when EMS has not changed, the sheet is compared in full this often (5 to 1440 minutes), which puts
            // right anything edited by hand in the sheet.
            'repair_minutes' => max(5, min(1440, (int) env('EQUIPMENT_SHEET_REPAIR_MINUTES', 60))),
        ],
    ],

    // The AIMS database the assets:import-aims-* and movements:import-aims commands read from.
    'aims' => [
        'connection' => env('DB_AIMS_CONNECTION', 'sqlsrv_aims'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
