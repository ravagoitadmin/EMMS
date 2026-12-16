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

    // The AppSheet app technicians and verifiers use. EMS sends it inspections created or cancelled in EMS, checklist
    // templates and the technician / verifier lists through the AppSheet API (outbound HTTPS only). The API must be
    // enabled in AppSheet: Settings > Integrations > In. Sending is off until APPSHEET_PUSH_ENABLED=true.
    'appsheet' => [
        'enabled' => (bool) env('APPSHEET_PUSH_ENABLED', false),
        'app_id' => env('APPSHEET_APP_ID'),
        'access_key' => env('APPSHEET_ACCESS_KEY'),
        'base_url' => env('APPSHEET_API_URL', 'https://api.appsheet.com/api/v2'),
        // The link technicians and verifiers open to do an inspection. EMS sends them no inspection email while empty.
        'app_url' => env('APPSHEET_APP_URL'),
        'timeout' => max(5, (int) env('APPSHEET_TIMEOUT_SECONDS', 30)),
        // How often (minutes, 1 to 60) lessees:sync compares the EMS lessees with the AppSheet lessees tab.
        'lessees_sync_minutes' => min(60, max(1, (int) env('APPSHEET_LESSEES_SYNC_MINUTES', 2))),
        // How often (minutes, 1 to 60) appsheet:push-members compares the EMS users and roles with AppSheet.
        'members_sync_minutes' => min(60, max(1, (int) env('APPSHEET_MEMBERS_SYNC_MINUTES', 2))),
        // Whether EMS adds the checklist item rows and the "Created" log row of a new inspection. Turn off only if an
        // AppSheet bot already adds them when an inspection row is added, or they would be doubled.
        'ems_adds_items' => (bool) env('APPSHEET_EMS_ADDS_ITEMS', true),
        'ems_adds_logs' => (bool) env('APPSHEET_EMS_ADDS_LOGS', true),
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
