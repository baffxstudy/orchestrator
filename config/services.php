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
    

    'ml' => [
    'base_url'       => env('ML_SERVICE_URL', 'http://localhost:7059'),
    'timeout'        => env('ML_SERVICE_TIMEOUT', 300),
    'retry_attempts' => env('ML_SERVICE_RETRY_ATTEMPTS', 5),
    ],
    'public_api' => [
    'url' => env('PUBLIC_SLIP_API'),
    'timeout' => env('PUBLIC_API_TIMEOUT', 300),
    ],




    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];

