<?php

/*
 * Multi-pharmacy platform (Pharnix). Staff of every pharmacy open the POS at one
 * shared address (pos_host), which talks to the API at app_host; riders' app uses
 * app_host too. The pharmacy comes from the sign-in. Public websites use
 * <code>.<base_domain> or a custom domain (central `domains` table).
 */
return [
    // The API's shared host: requests here name their pharmacy with X-Tenant.
    'app_host' => env('TENANCY_APP_HOST', 'pharnix-api.hivelabsbd.com'),
    // The POS everyone signs in to (its origin must be in CORS_ALLOWED_ORIGINS).
    'pos_host' => env('TENANCY_POS_HOST', 'pharnix.hivelabsbd.com'),
    'admin_host' => env('TENANCY_ADMIN_HOST', 'admin.hivelabsbd.com'),
    'base_domain' => env('TENANCY_BASE_DOMAIN', 'hivelabsbd.com'),
    'db_prefix' => env('TENANCY_DB_PREFIX', 'ph_'),
    // How pharmacy MySQL databases come to exist: 'server' (the app creates them; VPS) or
    // 'panel' (made in the hosting panel first; shared hosting, where the prefix is `<account>_ph_`).
    'databases' => env('TENANCY_DATABASES', 'server'),
    // Never a pharmacy code (codes become <code>.<base_domain>). The platform's own
    // hosts above are refused as well, whatever they are set to.
    'reserved' => [
        'admin', 'www', 'api', 'app', 'mail', 'console', 'static', 'assets', 'cdn',
        'help', 'support', 'status', 'billing', 'pharnix', 'pharnix-api',
    ],
];
