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

    'forecasting' => [
        'model_version' => 'daily-v3-sarima101-0107-prophet-weekly-selective-refit',
        'key' => env('ML_FORECASTING_KEY', ''),
        'cache_connection' => env('ML_FORECAST_CACHE_CONNECTION', 'cache'),
    ],

    'ml_service_url' => env('ML_SERVICE_URL', 'http://localhost:8001'),
    'ml_forecasting_enabled' => env('ML_FORECASTING_ENABLED', false),

];
