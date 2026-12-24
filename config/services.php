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

    'e2b_adapter' => [
        'identifier' => env('E2B_ADAPTER_IDENTIFIER'),
        'shared_secret' => env('E2B_ADAPTER_SHARED_SECRET'),
        'signature_tolerance' => (int) env('E2B_ADAPTER_SIGNATURE_TOLERANCE', 300),
        'max_attempts' => (int) env('E2B_ADAPTER_MAX_ATTEMPTS', 5),
        'claim_lease_seconds' => (int) env('E2B_ADAPTER_CLAIM_LEASE_SECONDS', 300),
        'retry_base_seconds' => (int) env('E2B_ADAPTER_RETRY_BASE_SECONDS', 30),
    ],

    'regulated_evidence' => [
        'trusted_ed25519_keys' => json_decode((string) env('REGULATED_EVIDENCE_ED25519_KEYS', '{}'), true) ?: [],
    ],

];
