<?php

/*
 * Multi-pharmacy platform. Staff and riders of every pharmacy use one shared link
 * (app_host); the pharmacy comes from the sign-in. Public websites use
 * <code>.<base_domain> or a custom domain (central `domains` table).
 */
return [
    'app_host' => env('TENANCY_APP_HOST', 'app.hivelabsbd.com'),
    'admin_host' => env('TENANCY_ADMIN_HOST', 'admin.hivelabsbd.com'),
    'base_domain' => env('TENANCY_BASE_DOMAIN', 'hivelabsbd.com'),
    'db_prefix' => env('TENANCY_DB_PREFIX', 'ph_'),
    'reserved' => [
        'admin', 'www', 'api', 'app', 'mail', 'console', 'static', 'assets', 'cdn',
        'help', 'support', 'status', 'billing',
    ],
];
