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

    'telegram_security' => [
        'bot_token' => env('TELEGRAM_SECURITY_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_SECURITY_CHAT_ID'),
        'bot_username' => env('TELEGRAM_SECURITY_BOT_USERNAME', 'codebridge_alerts_bot'),
    ],

    'internal' => [
        'token' => env('INTERNAL_SERVICE_TOKEN', env('JWT_SECRET')),
        'operations_app_key' => env('OPERATIONS_SERVICE_APP_KEY', env('APP_CLIENT_KEY')),
        'operations_url' => rtrim((string) env('OPERATIONS_SERVICE_URL', 'http://operations-service/api/v1'), '/'),
        'timeout_ms' => max(200, (int) env('INTERNAL_SERVICE_TIMEOUT_MS', 1500)),
    ],

];
