<?php

return [

    'chatgpt_plan' => [
        'client_id' => env('CHATGPT_PLAN_CLIENT_ID'),
        'client_secret' => env('CHATGPT_PLAN_CLIENT_SECRET'),
        'auth_method' => env('CHATGPT_PLAN_CLIENT_AUTH', 'client_secret_post'),
        'callback' => env('CHATGPT_PLAN_CALLBACK'),
        'model' => env('CHATGPT_PLAN_MODEL'),
    ],

    'revenuecat' => [
        'secret_key' => env('QUIZ_REVENUECAT_SECRET_KEY'),
        'public_key' => env('QUIZ_REVENUECAT_PUBLIC_KEY', 'appl_anBImHZdkXusQMpLGpXbnFLABPX'),
        'entitlement' => env('QUIZ_REVENUECAT_ENTITLEMENT', 'Foot90Pro'),
    ],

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

    'quiz_country_url' => env('QUIZ_COUNTRY_URL', 'https://api.country.is'),

    'quiz_oauth' => [
        'google' => [
            'client_id' => env('QUIZ_GOOGLE_CLIENT_ID'),
            'client_secret' => env('QUIZ_GOOGLE_CLIENT_SECRET'),
            'redirect_uri' => env('QUIZ_GOOGLE_REDIRECT_URI'),
        ],
        'apple' => [
            'client_id' => env('QUIZ_APPLE_CLIENT_ID'),
            'client_secret' => env('QUIZ_APPLE_CLIENT_SECRET'),
            'redirect_uri' => env('QUIZ_APPLE_REDIRECT_URI'),
        ],
    ],

    'quiz_native_oauth' => [
        'apple' => env('QUIZ_APPLE_NATIVE_CLIENT_ID', '90.qla.dev'),
        'google_web' => env('QUIZ_GOOGLE_NATIVE_WEB_CLIENT_ID', '55969805341-4s6hf24e6oa6ro7mjho8u0elep32iu97.apps.googleusercontent.com'),
        'google_ios' => env('QUIZ_GOOGLE_NATIVE_IOS_CLIENT_ID', '55969805341-qm2gero4op9cpv0fli886dtq5gfkkugk.apps.googleusercontent.com'),
    ],
];
