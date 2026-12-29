<?php

/*
|--------------------------------------------------------------------------
| Module registry
|--------------------------------------------------------------------------
| One entry per legacy `<modul>-mysql` backend of laksamana-office.
|
| - `connection`: the Laravel DB connection its models use. Every Modul has
|   its own DB_<KEY>_CONNECTION override, so event and ticketing can move to
|   `core` independently even though they still share `legacy_ems` by default.
| - `maintenance`: opt-in write guard for an offline cutover. Reads continue;
|   set <KEY>_MAINTENANCE=true only after that Modul is ready to freeze.
| - `database`: default legacy DB name (production naming). Override per
|   environment with DB_<ENV_KEY>_DATABASE (dev: lakk5493_db_dev_<mod>).
| - `data_dir`: existing on-disk folder the legacy backend writes files to.
|   Kept byte-compatible so old and new backends can run side by side.
| - `legacy`: URL path(s) of the old backend, mirrored by the compat routes.
|
| config/database.php reads this file to build the connections, so it must
| stay a plain array without calls to config().
*/

$modules = [
    // server_sql_mode: every legacy connection leaves sql_mode to the server — the old
    // PDO backends never set it, and production is non-strict (it stores e.g. hlife dreams
    // year "" as tahun=0, which strict mode rejects). `core` stays strict; services that
    // rely on the coercion must coerce explicitly (#97). DB_<ENV>_SQL_MODE pins a mode.
    'account' => ['env' => 'ACCOUNT',   'database' => 'lakk5493_db_account',   'legacy' => 'account-api-mysql', 'server_sql_mode' => true],
    'absensi' => ['env' => 'ABSENSI',   'database' => 'lakk5493_db_absensi',   'legacy' => 'absensi/api', 'server_sql_mode' => true],
    'akademi' => ['env' => 'AKADEMI',   'database' => 'lakk5493_db_akademi',   'legacy' => 'akademi-api-mysql',   'data_dir' => '/home/lakk5493/akademi-db', 'server_sql_mode' => true],
    // bd data_dir: sub-task attachments (BdFiles). '' = storage/app/bd-files; BD_DATA_DIR shares the
    // folder of the old bd-api-mysql (bd-db/ next to it) so both Offices open each other's files.
    'bd' => ['env' => 'BD',        'database' => 'lakk5493_db_bd',        'legacy' => 'bd-api-mysql', 'data_dir' => '', 'server_sql_mode' => true],
    'dw' => ['env' => 'DW',        'database' => 'lakk5493_db_dw',        'legacy' => 'dw-api-mysql', 'server_sql_mode' => true],
    // event+ticketing share the legacy EMS database, but their connection and maintenance switches are independent.
    'event' => ['env' => 'EMS',       'database' => 'lakk5493_db_ems',       'legacy' => 'event-api-mysql',     'data_dir' => '/home/lakk5493/event-db', 'server_sql_mode' => true],
    'ticketing' => ['env' => 'EMS',       'database' => 'lakk5493_db_ems',       'legacy' => 'ticketing-api', 'server_sql_mode' => true],
    'finance' => ['env' => 'FINANCE',   'database' => 'lakk5493_db_finance',   'legacy' => 'finance-api-mysql', 'server_sql_mode' => true],
    'hlife' => ['env' => 'HLIFE',     'database' => 'lakk5493_db_hlife',     'legacy' => 'howandi-life-api-mysql', 'server_sql_mode' => true],
    'hr' => ['env' => 'HR',        'database' => 'lakk5493_db_hr',        'legacy' => 'hr-api-mysql', 'server_sql_mode' => true],
    'jadwal' => ['env' => 'JADWAL',    'database' => 'lakk5493_db_jadwal',    'legacy' => 'jadwal-api-mysql', 'server_sql_mode' => true],
    'kompas' => ['env' => 'KOMPAS',    'database' => 'lakk5493_db_kompas',    'legacy' => 'kompas-api-mysql',    'data_dir' => '/home/lakk5493/kompas-db', 'server_sql_mode' => true],
    'konten' => ['env' => 'KONTEN',    'database' => 'lakk5493_db_konten',    'legacy' => 'konten-api-mysql',    'data_dir' => '/home/lakk5493/konten-db', 'server_sql_mode' => true],
    'marketing' => ['env' => 'MARKETING', 'database' => 'lakk5493_db_marketing', 'legacy' => 'marketing-api-mysql', 'data_dir' => '/home/lakk5493/marketing-db', 'server_sql_mode' => true],
    // menu is greenfield and lives in `core` from day one (docs/db/menu.md): no legacy
    // backend, no `legacy` key, no importer. `database` is unused — it only gives the
    // connection-building loop a key (config/database.php builds an unused legacy_menu).
    'menu' => ['env' => 'MENU', 'database' => 'lakk5493_db_menu', 'connection' => 'core'],
    // news is greenfield on `core` like menu (homepage docs/12-NEWS-API-REQUEST.md):
    // no legacy backend, no importer; `database` is unused.
    'news' => ['env' => 'NEWS', 'database' => 'lakk5493_db_news', 'connection' => 'core'],
    // homepage is greenfield on `core` like menu/news: it owns only the
    // `homepage_event` switch (which EMS event is on the public website). The
    // event data itself stays in EMS and is read through EventState.
    'homepage' => ['env' => 'HOMEPAGE', 'database' => 'lakk5493_db_homepage', 'connection' => 'core'],
    // promo is greenfield on `core` like menu/news/homepage: the Office module
    // Promo & Voucher (docs/api/promo.md). No legacy backend, no importer.
    'promo' => ['env' => 'PROMO', 'database' => 'lakk5493_db_promo', 'connection' => 'core'],
    // hris is greenfield on `core` like menu/news/homepage (ADR-0009): no
    // legacy backend, no importer; `database` is unused.
    'hris' => ['env' => 'HRIS', 'database' => 'lakk5493_db_hris', 'connection' => 'core'],
    // infopagi owns no database: it only reads event+marketing for the 07:00
    // briefing (shared connection, resolved per query). Registered so the
    // maintenance middleware resolves; the v1 gate stays `module:reservasi`
    // (same n8n token as the recap endpoint).
    'infopagi' => ['env' => 'INFOPAGI', 'database' => 'lakk5493_db_ems', 'connection' => 'core'],
    'reservasi' => ['env' => 'RESERVASI', 'database' => 'lakk5493_db_reservasi', 'legacy' => 'reservasi-api-mysql', 'data_dir' => '/home/lakk5493/reservasi-db', 'server_sql_mode' => true],
    'stock' => ['env' => 'STOCK',     'database' => 'lakk5493_db_stock',     'legacy' => 'stock-api-mysql',     'data_dir' => '/home/lakk5493/data-latih', 'server_sql_mode' => true],
    // automation owns no database: the read-only n8n feeds (#234) read
    // reservasi, event and marketing through the single `automation_ro`
    // connection (config/database.php) or the module connections locally.
    // Registered so the maintenance middleware resolves; it is not a Modul
    // anyone is granted — the token ability `automation:read` is the gate.
    'automation' => ['env' => 'AUTOMATION', 'database' => 'lakk5493_db_reservasi', 'connection' => 'core'],
    // radar owns no database: the read-only board joins marketing, event,
    // reservasi and bd on the server. Registered so the maintenance
    // middleware resolves; the v1 gate stays `module:radar`.
    'radar' => ['env' => 'RADAR', 'database' => 'lakk5493_db_ems', 'connection' => 'core'],
    // pembayaran owns no database: Mandiri SNAP QRIS (config/snap.php) for the
    // n8n bots. Registered so the maintenance middleware resolves; the gate is
    // the automation token (v1) and the SNAP signature (callback).
    'pembayaran' => ['env' => 'PEMBAYARAN', 'database' => 'lakk5493_db_reservasi', 'connection' => 'core'],
];

// Legacy routes dispatch by action, not HTTP method. During an offline cutover
// only these actions may continue; unknown and every write action are refused.
$legacyPolicies = [
    'account' => [
        'default' => 'ping',
        'read' => ['whoami', 'listUsers', 'listModules', 'listAccess', 'listModuleMembers', 'listModuleRoster', 'listDivisiRoster', 'sessionRefresh', 'ping', 'stats'],
    ],
    'absensi' => [
        'default' => 'konteks',
        'read' => ['konteks', 'wajahDaftar', 'antrean', 'rekap', 'ping', 'stats'],
    ],
    'akademi' => [
        'default' => 'getAll',
        'read' => ['getAll', 'stats', 'trainingStats', 'receipt', 'ping'],
    ],
    'bd' => [
        'default' => 'getAll',
        'read' => ['getAll', 'stats', 'ping'],
    ],
    'dw' => [
        'default' => 'getAll',
        'read' => ['getAll', 'jadwalDW', 'stats', 'ping'],
    ],
    'event' => [
        'default' => 'getAll',
        'read' => ['getAll', 'stats', 'ping', 'eventsHari', 'file'],
    ],
    'ticketing' => [
        'default' => 'events',
        'read' => ['ping', 'events', 'event', 'poster', 'denah', 'order', 'saya', 'tiketSaya'],
    ],
    'finance' => [
        'default' => 'getAll',
        'query_first' => true,
        'read' => ['getAll', 'ping', 'stats', 'brankasGet', 'invStatus', 'invBerkas', 'invDaftar', 'invAntre'],
    ],
    'hlife' => [
        'default' => '',
        'read' => ['ping', 'stats', 'getAll'],
    ],
    'hr' => [
        'default' => '',
        'read' => ['ping', 'stats', 'getAll'],
    ],
    'jadwal' => [
        'default' => 'getAll',
        'read' => ['getAll', 'shiftHari', 'headIds', 'stats', 'ping'],
    ],
    'kompas' => [
        'default' => 'getAll',
        'read' => ['getAll', 'omsetPic', 'stats', 'ping', 'performaDivisi', 'investorRingkas', 'investorAgenda', 'investorLaporFile', 'analyticsGet', 'voidList', 'briList', 'posList', 'posEkspor'],
    ],
    'konten' => [
        'default' => 'getAll',
        'read' => ['getAll', 'stats', 'ping', 'receipt'],
    ],
    'marketing' => [
        'default' => 'getAll',
        'read' => ['getAll', 'stats', 'ping', 'eventsHari', 'dpMasuk', 'designReqs', 'designReq', 'receipt'],
    ],
    'reservasi' => [
        'default' => 'getAll',
        'read' => ['getAll', 'getFile', 'stats', 'ping'],
    ],
    'stock' => [
        'default' => '',
        'method_guard' => true,
        'error_style' => 'status',
    ],
];

foreach ($modules as $key => &$m) {
    $envKey = strtoupper($key);
    // A per-Modul override wins; an explicit registry `connection` (menu: core) comes
    // next; then the shared env connection keeps existing deployments unchanged,
    // including event+ticketing on legacy_ems.
    $m['connection'] = env(
        'DB_'.$envKey.'_CONNECTION',
        $m['connection'] ?? env('DB_'.$m['env'].'_CONNECTION', 'legacy_'.strtolower($m['env']))
    );
    $m['maintenance'] = filter_var(env($envKey.'_MAINTENANCE', false), FILTER_VALIDATE_BOOL);
    if (isset($m['data_dir'])) {
        $m['data_dir'] = env(strtoupper($key).'_DATA_DIR', $m['data_dir']);
    }
}
unset($m);

// A read-only pin to a production database (`?source=prod` in the recap/morning
// reports). Empty host/database/username = not pinned.
$prodPin = fn (string $prefix) => [
    'host' => (string) env($prefix.'HOST', ''),
    'port' => (int) env($prefix.'PORT', 3306),
    'database' => (string) env($prefix.'DATABASE', ''),
    'username' => (string) env($prefix.'USERNAME', ''),
    'password' => (string) env($prefix.'PASSWORD', ''),
];

return [
    'modules' => $modules,
    'legacy_policies' => $legacyPolicies,

    // Read-only stubs for databases that have no Office backend yet (out of v1 scope).
    'extra_connections' => [
        'LMB' => 'lakk5493_db_lmb',
        'SITE' => 'lakk5493_laksamanamuda',
    ],

    // Label reported by legacy `ping`/`stats` (the old ENV_LABEL): 'produksi' | 'dev' | 'lokal'.
    'env_label' => env('LAKSAMANA_ENV_LABEL', 'lokal'),

    // Optional shared API_TOKEN the old backends accepted via ?token= / body.token.
    // Empty = open (the default everywhere today). Only honoured on legacy routes.
    'legacy_api_token' => env('LEGACY_API_TOKEN', ''),

    // stock: team scoping of usage/waste/serah (legacy BATAS_PER_TIM). Unset = on only when
    // the env label is 'dev' (legacy default); production turns it on deliberately.
    'stock_batas_per_tim' => env('STOCK_BATAS_PER_TIM'),

    // ticketing (public shop): the old config.php constants. Local and dev runs use
    // XENDIT_MOCK and never reach the real Xendit or SMTP.
    'ticketing' => [
        'xendit_secret' => env('XENDIT_SECRET'),
        'xendit_callback' => env('XENDIT_CALLBACK'),
        'xendit_mock' => filter_var(env('XENDIT_MOCK', false), FILTER_VALIDATE_BOOL),
        'admin_fee' => (int) env('TIX_ADMIN_FEE', 5000),
        'hold_minutes' => (int) env('TIX_HOLD_MINUTES', 10),
        'bayar_menit' => (int) env('TIX_BAYAR_MENIT', 10),
        'max_per_pesanan' => (int) env('TIX_MAX_PER_PESANAN', 10),
        'site_url' => env('TIX_SITE_URL', ''),
        'event_files_dir' => env('EVENT_FILES_DIR', ''),
        'event_api_url' => env('EVENT_API_URL', ''),
        'smtp_host' => env('TIX_SMTP_HOST', ''),
        'smtp_port' => (int) env('TIX_SMTP_PORT', 465),
        'smtp_user' => env('TIX_SMTP_USER', ''),
        'smtp_pass' => env('TIX_SMTP_PASS', ''),
        'smtp_from_name' => env('TIX_SMTP_FROM_NAME', 'Laksamana Muda'),
    ],

    // Read here, never with env() in app code: once `config:cache` runs, env()
    // outside config/ returns null (docs/deploy.md "Route and config cache").
    'prod_pins' => [
        'reservasi_recap' => $prodPin('RESERVASI_RECAP_PROD_'),
        'event_info' => $prodPin('EVENT_INFO_PROD_'),
        'marketing_info' => $prodPin('MARKETING_INFO_PROD_'),
    ],

    // konten (Campaign analytics). `secrets` is keyed by the env name; a
    // non-empty value wins over the key typed in Pengaturan (cg_setting).
    'konten' => [
        'secrets' => [
            'META_MODEL_API_KEY' => (string) env('META_MODEL_API_KEY', ''),
            'TIKTOK_CLIENT_KEY' => (string) env('TIKTOK_CLIENT_KEY', ''),
            'TIKTOK_CLIENT_SECRET' => (string) env('TIKTOK_CLIENT_SECRET', ''),
            'INSTAGRAM_APP_ID' => (string) env('INSTAGRAM_APP_ID', ''),
            'INSTAGRAM_APP_SECRET' => (string) env('INSTAGRAM_APP_SECRET', ''),
            'GOOGLE_CLIENT_ID' => (string) env('GOOGLE_CLIENT_ID', ''),
            'GOOGLE_CLIENT_SECRET' => (string) env('GOOGLE_CLIENT_SECRET', ''),
            'GOOGLE_PLACES_KEY' => (string) env('GOOGLE_PLACES_KEY', ''),
            'META_ADS_TOKEN' => (string) env('META_ADS_TOKEN', ''),
        ],
        // Public base of this API (OAuth redirect URIs). Empty = https:// + SERVER_NAME.
        'api_public_url' => (string) env('API_PUBLIC_URL', ''),
        // Where the Vue Office lives (OAuth callbacks land there). Empty = APP_URL.
        'office_vue_url' => (string) env('OFFICE_VUE_URL', ''),
    ],

    // Public career website (recruitment Phase 4, /api/v1/karir/*).
    // `origins` are the only browser origins allowed on those paths (CORS_ALLOWED_ORIGINS does not apply there).
    // `url` builds the share links shown to HR. `trusted_proxies` lists the proxies (IPs or CIDRs)
    // whose X-Forwarded-For header is believed for rate limiting; empty = always use the socket address.
    'karir' => [
        'origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('KARIR_ORIGINS', 'https://career.laksamanamuda.id,http://localhost:3005'))))),
        'url' => rtrim((string) env('KARIR_URL', 'https://career.laksamanamuda.id'), '/'),
        'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('KARIR_TRUSTED_PROXIES', ''))))),
    ],

    // howandi-life's own API_TOKEN (checked by its compat controller only). It is
    // embedded in the frontend HTML, so it is not a secret. Empty = open.
    'hlife_api_token' => env('HLIFE_API_TOKEN', 'HL-5mHh8Lfu8bpiPMkgtRphSmvM'),
];
