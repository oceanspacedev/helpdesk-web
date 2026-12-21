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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Login email (kode OTP + magic link) memakai mailer default Laravel (MAIL_*).
    'email_login' => [
        'expires_in' => (int) env('EMAIL_LOGIN_EXPIRES_IN', 600),
    ],

    'whatsapp_gateway' => [
        // An empty WAG_URL= line still falls back to WagHub.
        'url' => env('WAG_URL') ?: 'https://waghub.mekayastudio.com',
        'token' => env('WAG_TOKEN'),
        // Keep well below PHP max_execution_time (often 30s) even when several
        // notifications are sent on the same sync request.
        'connect_timeout' => (float) env('WA_CONNECT_TIMEOUT', 5),
        'timeout' => (float) env('WA_API_TIMEOUT', 8),
    ],

    'helpdesk_mcp' => [
        // Legacy/bootstrap fallbacks. Runtime consumers resolve the encrypted
        // database settings first through HelpdeskMcpConfiguration.
        'token' => env('HELPDESK_MCP_TOKEN'),
        'tokens' => array_values(array_filter(array_map(
            'trim',
            explode(',', implode(',', [
                (string) env('HELPDESK_MCP_TOKEN', ''),
                (string) env('HELPDESK_MCP_TOKENS', ''),
            ])),
        ))),
        'intake_ttl_minutes' => env('HELPDESK_MCP_INTAKE_TTL_MINUTES', 30),
        'rate_limit_per_minute' => env('HELPDESK_MCP_RATE_LIMIT_PER_MINUTE', 300),
        'identity_pepper' => env('HELPDESK_MCP_IDENTITY_PEPPER'),
        'identity_assertion_secret' => env('HELPDESK_MCP_IDENTITY_ASSERTION_SECRET'),
        'identity_assertion_leeway_seconds' => env('HELPDESK_MCP_IDENTITY_ASSERTION_LEEWAY_SECONDS', 300),
        'local_client_id' => env('HELPDESK_MCP_LOCAL_CLIENT_ID'),
    ],

    'whatsapp_otp' => [
        'ttl_minutes' => env('WHATSAPP_OTP_TTL_MINUTES', env('PHONE_OTP_LOGIN_TTL_MINUTES', 5)),
    ],

    'phone_otp_login' => [
        'ttl_minutes' => env('PHONE_OTP_LOGIN_TTL_MINUTES', 5),
    ],

    'talenta' => [
        // Path file JSON berisi data karyawan (struktur: { "data": { "data": [...] } })
        // Digunakan untuk auto-registrasi akun saat login OTP WhatsApp.
        // Berisi data pribadi karyawan: simpan di storage/app (di-ignore Git), jangan di repo.
        'employee_file' => env('TALENTA_EMPLOYEE_FILE', storage_path('app/talenta-list-employee.json')),

        // Nama divisi Talenta => nama divisi Helpdesk yang sudah ada, dipakai
        // php artisan helpdesk:sync-employees. Divisi lain dibuat otomatis.
        'division_aliases' => [
            'IT SUPPORT' => 'IT',
            'HUMAN CAPITAL' => 'HR',
        ],
    ],
];
