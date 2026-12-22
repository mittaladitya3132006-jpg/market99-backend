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
    'stock' => [
        'url'   => env('EXT_STOCK_API_URL'),
        'token' => env('EXT_STOCK_API_TOKEN'),
    ],
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
    ],
    'groq' => [
        'key' => env('GROQ_API_KEY'),
    ],
    'gstzen' => [
        'api_key' => env('GSTZEN_API_KEY'),
    ],
    'oracle' => [
        'default_organization_id'   => env('ORACLE_DEFAULT_ORGANIZATION_ID'),
        'default_organization_code' => env('ORACLE_DEFAULT_ORGANIZATION_CODE', 'CCMROH'),
        'remittance_bank_account_number' => env('ORACLE_REMITTANCE_BANK_ACCOUNT_NUMBER'),
        'default_taxation_country'  => env('ORACLE_DEFAULT_TAXATION_COUNTRY', 'India'),
        'default_tax_classification_code' => env('ORACLE_DEFAULT_TAX_CLASSIFICATION_CODE'),
    ],
    'oic' => [
        'base_url'    => env('OIC_BASE_URL', 'https://market99-dev-oic-instance-bmvmfoerc0n7-bo.integration.ap-mumbai-1.ocp.oraclecloud.com'),
        'username'    => env('OIC_USERNAME'),
        'password'    => env('OIC_PASSWORD'),
        'onhand_path' => env('OIC_ONHAND_PATH', '/ic/api/integration/v1/flows/rest/M99_ITEM_ONHAN_INVEN_GREAT_ZERO/1.0/temp'),
        'timeout'     => (int) env('OIC_TIMEOUT', 120),
    ],

];
