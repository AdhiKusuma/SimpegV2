<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    'credit' => [
        'enabled' => filter_var(env('CREDIT_API_ENABLED', env('SSO_ENABLED', false)), FILTER_VALIDATE_BOOL),
        'base_url' => env('CREDIT_API_BASE_URL', 'https://devsso.bkkjateng.co.id'),
        'app' => env('CREDIT_API_APP', env('SSO_APP', 'simpeg')),
        'app_token' => env('CREDIT_API_APP_TOKEN', env('SSO_APP_TOKEN', '')),
        'use_sso_session' => filter_var(env('CREDIT_API_USE_SSO_SESSION', false), FILTER_VALIDATE_BOOL),
    ],

    'sso' => [
        'enabled' => filter_var(env('SSO_ENABLED', false), FILTER_VALIDATE_BOOL),
        'base_url' => env('SSO_BASE_URL', 'http://localhost/rest_api_sso'),
        'app' => env('SSO_APP', 'simpeg'),
        'app_token' => env('SSO_APP_TOKEN', ''),
        'login_type' => env('SSO_LOGIN_TYPE', 'prod'),
        'timeout' => (int) env('SSO_TIMEOUT', 10),
        'connect_timeout' => (int) env('SSO_CONNECT_TIMEOUT', 5),
        'verify' => filter_var(env('SSO_VERIFY', true), FILTER_VALIDATE_BOOL),
        // Use the operating system CA store by default. A custom bundle can
        // still be supplied explicitly through SSO_CA_BUNDLE when required.
        'ca_bundle' => env('SSO_CA_BUNDLE', ''),
    ],

];
