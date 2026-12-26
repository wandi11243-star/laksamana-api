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

    // Web Push via the laksamana-push service (PushKirim in app/Support)
    'push' => [
        'url' => env('PUSH_URL', 'https://teamv1.laksamanamuda.id/push'),
        'key' => env('PUSH_SEND_KEY'),
    ],

    // Company WhatsApp through GOWA (App\Support\Gowa) for Task Management
    // agenda messages. GOWA_AUTH = "user:password" (basic auth), GOWA_DEVICE_ID
    // the X-Device-Id header. GOWA_UJI = one number that receives EVERY message
    // instead (test mode; nothing reaches a group).
    'gowa' => [
        'url' => env('GOWA_URL', 'https://gowa.laksamanamuda.id'),
        'auth' => env('GOWA_AUTH'),
        'device' => env('GOWA_DEVICE_ID'),
        'uji' => env('GOWA_UJI'),
        // The Purchasing number: vendor orders from Monitor Order go out from it,
        // so the n8n "Admin Purchasing" agent reads the vendors' replies.
        'device_purchasing' => env('GOWA_DEVICE_PURCHASING', 'purchasing'),
        // "PURCHASING - LAKSAMANA": told who sent which vendor orders. Empty = no report.
        'grup_purchasing' => env('GOWA_GRUP_PURCHASING', '120363381938202238@g.us'),
    ],

    // Weak Office PINs (LM-SEC-006, Des 2026). PIN_LEMAH_WA = the owner's
    // WhatsApp: a login with a weak PIN and the nightly lock summary go there
    // (empty = no message). PIN_LEMAH_MULAI = the day enforcement started
    // (YYYY-MM-DD): from then a login that must change its PIN reaches only
    // /me, PUT /me/pin and logout, and `account:kunci-pin-lemah` locks an account still on a weak
    // PIN 7 days after that day or after it was asked to change, whichever is
    // later. Empty = nothing is ever locked.
    'pin_lemah' => [
        'wa' => env('PIN_LEMAH_WA'),
        'mulai' => env('PIN_LEMAH_MULAI'),
    ],

    // POS ESB sales API (kompas esb/sales). The token opens every sale of the
    // company: server config only, never sent to a browser.
    'esb' => [
        'token' => env('ESB_TOKEN'),
        'url' => env('ESB_URL'),
    ],

    // ESB Core API (P&L report for Analytics › Pengeluaran). JWT from /auth/login;
    // the account opens the company's books: server config only.
    'esb_core' => [
        'url' => env('ESB_CORE_URL'),
        'username' => env('ESB_CORE_USERNAME'),
        'password' => env('ESB_CORE_PASSWORD'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
