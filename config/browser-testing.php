<?php

return [
    'enabled' => (bool) env('BROWSER_FIXTURE_ENABLED', false),

    'central_database' => env('BROWSER_FIXTURE_CENTRAL_DATABASE', 'magjp_browser'),
    'tenant_id' => env('BROWSER_FIXTURE_TENANT_ID', 'browser-e2e'),
    'tenant_domain' => env('BROWSER_FIXTURE_TENANT_DOMAIN', 'browser-e2e.localhost'),
    'attempt_id' => env(
        'BROWSER_FIXTURE_ATTEMPT_ID',
        '00000000-0000-4000-8000-000000000042',
    ),
    'app_container_ip' => env('BROWSER_APP_IP', '172.30.30.10'),
    'compose_project' => env('BROWSER_COMPOSE_PROJECT', 'magjp-browser'),
    'app_image' => env('BROWSER_APP_IMAGE', 'magjp-browser-app'),
    'app_port' => env('BROWSER_APP_PORT', 18080),
    'mysql_volume' => env('BROWSER_MYSQL_VOLUME', 'magjp-browser-mysql'),
    'subnet' => env('BROWSER_SUBNET', '172.30.30.0/24'),
    'mysql_container_ip' => env('BROWSER_MYSQL_IP', '172.30.30.20'),
    'redis_container_ip' => env('BROWSER_REDIS_IP', '172.30.30.30'),
    'base_url' => env('BROWSER_BASE_URL', 'http://localhost:18080'),
    'tenant_url' => env('BROWSER_TENANT_URL', 'http://browser-e2e.localhost:18080'),
    'manifest_path' => storage_path('framework/testing/magjp-browser-fixture.json'),
    'lock_name' => 'magjp:browser-fixture:v1',

    'credentials' => [
        'password' => env('BROWSER_FIXTURE_PASSWORD', 'Magjp-browser-2026!'),
        'super_admin' => [
            'name' => env('BROWSER_SUPER_ADMIN_NAME', 'MAGJP Test Administrator'),
            'email' => env('BROWSER_SUPER_ADMIN_EMAIL', 'admin@magjp.test'),
        ],
        'shop_admin' => [
            'name' => env('BROWSER_SHOP_ADMIN_NAME', 'Maria Santos'),
            'email' => env('BROWSER_SHOP_ADMIN_EMAIL', 'owner@browser-e2e.test'),
        ],
        'cashier' => [
            'name' => env('BROWSER_CASHIER_NAME', 'Carlo Reyes'),
            'email' => env('BROWSER_CASHIER_EMAIL', 'cashier@browser-e2e.test'),
        ],
        'technician' => [
            'name' => env('BROWSER_TECHNICIAN_NAME', 'Tomas Cruz'),
            'email' => env('BROWSER_TECHNICIAN_EMAIL', 'technician@browser-e2e.test'),
        ],
    ],
];
