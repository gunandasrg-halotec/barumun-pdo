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

    /*
     * PDO-PGU-01 — sambungan ke server MCP `barumun-rkap` untuk membaca pagu
     * (tool get_pagu / RKT-01). Dibiarkan kosong berarti pengecekan pagu tidak
     * aktif: PDO berjalan seperti sebelumnya dan pemeriksaan ditandai
     * `tidak_tersedia`, bukan gagal.
     */
    'rkap_mcp' => [
        'url'   => env('RKAP_MCP_URL'),
        'token' => env('RKAP_MCP_TOKEN'),
    ],

    'payroll_internal_api' => [
        'base_url' => env('PAYROLL_INTERNAL_API_BASE_URL'),
        'token' => env('PAYROLL_INTERNAL_API_TOKEN'),
    ],
];
