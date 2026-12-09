<?php

/*
 * Bank payments over SNAP (Standar Nasional Open API Pembayaran, ASPI).
 * First partner: Bank Mandiri, dynamic QRIS (QR MPM) for reservation DPs.
 *
 * Xendit stays the live provider until the owner flips PAYMENT_PROVIDER;
 * nothing here runs unless SNAP_MANDIRI_ENABLED=true and the credentials
 * Mandiri issues are filled in. Key files live outside the repo
 * (e.g. /home/lakk5493/snap/), never in .env as text and never in Git.
 */
return [
    // Which provider the bots should use for a new DP: xendit | mandiri.
    'payment_provider' => env('PAYMENT_PROVIDER', 'xendit'),

    'mandiri' => [
        'enabled' => filter_var(env('SNAP_MANDIRI_ENABLED', false), FILTER_VALIDATE_BOOL),
        // Sandbox or production host, without a trailing slash.
        'base_url' => rtrim((string) env('SNAP_MANDIRI_BASE_URL', ''), '/'),

        // Issued by Mandiri at onboarding.
        'client_id' => env('SNAP_MANDIRI_CLIENT_ID', ''),       // X-CLIENT-KEY
        'client_secret' => env('SNAP_MANDIRI_CLIENT_SECRET', ''), // HMAC key for service calls
        'partner_id' => env('SNAP_MANDIRI_PARTNER_ID', ''),     // X-PARTNER-ID
        'channel_id' => env('SNAP_MANDIRI_CHANNEL_ID', ''),     // CHANNEL-ID
        'merchant_id' => env('SNAP_MANDIRI_MERCHANT_ID', ''),
        'terminal_id' => env('SNAP_MANDIRI_TERMINAL_ID', ''),
        'store_id' => env('SNAP_MANDIRI_STORE_ID', ''),

        // Our RSA-2048 private key (PEM). Its public half was sent to Mandiri.
        'private_key_path' => env('SNAP_MANDIRI_PRIVATE_KEY_PATH', ''),
        // Mandiri's public key (PEM), used to verify the signature on their callbacks.
        'bank_public_key_path' => env('SNAP_MANDIRI_BANK_PUBLIC_KEY_PATH', ''),

        // How Mandiri signs the payment notification: asymmetric (SHA256withRSA,
        // Mandiri's private key) or symmetric (HMAC-SHA512 with the client secret).
        // To be confirmed with Mandiri; both are supported.
        'notify_signature' => env('SNAP_MANDIRI_NOTIFY_SIGNATURE', 'asymmetric'),
        // Accepted clock skew on X-TIMESTAMP of an incoming notification.
        'notify_max_skew_seconds' => (int) env('SNAP_MANDIRI_NOTIFY_MAX_SKEW', 600),

        // SNAP default paths; Mandiri may prefix them (e.g. /openapi). Override per env.
        'paths' => [
            'token' => env('SNAP_MANDIRI_PATH_TOKEN', '/v1.0/access-token/b2b'),
            'qr_generate' => env('SNAP_MANDIRI_PATH_QR_GENERATE', '/v1.0/qr/qr-mpm-generate'),
            'qr_query' => env('SNAP_MANDIRI_PATH_QR_QUERY', '/v1.0/qr/qr-mpm-query'),
        ],

        // Same 30 minutes as the Xendit invoices today.
        'qr_validity_minutes' => (int) env('SNAP_MANDIRI_QR_VALIDITY_MINUTES', 30),

        // Where a verified "paid" notification is handed on (n8n "Mandiri Lunas" webhook),
        // with a shared secret in the X-Laksamana-Token header.
        'forward_url' => env('SNAP_MANDIRI_FORWARD_URL', ''),
        'forward_token' => env('SNAP_MANDIRI_FORWARD_TOKEN', ''),
    ],
];
