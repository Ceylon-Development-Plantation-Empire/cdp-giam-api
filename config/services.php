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

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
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

    'centrix' => [
        'frontend_url' => env('CENTRIX_FRONTEND_URL'),
        'api_url' => env('CENTRIX_API_BASE_URL'),
        'client_id' => env('CENTRIX_CLIENT_ID'),
        'client_secret' => env('CENTRIX_CLIENT_SECRET'),
    ],

    'hrms' => [
        'api_url' => env('HRMS_API_BASE_URL'),
        'client_id' => env('HRMS_CLIENT_ID'),
        'client_secret' => env('HRMS_CLIENT_SECRET'),
    ],

    'payroll' => [
        'api_url' => env('PAYROLL_API_BASE_URL'),
        'client_id' => env('PAYROLL_CLIENT_ID'),
        'client_secret' => env('PAYROLL_CLIENT_SECRET'),
    ],

    'stockly' => [
        'base_url' => env('STOCKLY_BASE_URL', ''),
        'api_url' => env('STOCKLY_API_BASE_URL', ''),
    ],

    'project_api_keys' => [
        'pepper' => env('GIAM_API_KEY_PEPPER', env('APP_ENV') === 'production' ? '' : env('APP_KEY')),
    ],

];
