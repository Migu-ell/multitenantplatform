<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

$legacyCopyTestingFallback = env('APP_ENV') === 'testing';

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'central'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'central' => [
            'driver' => env('CENTRAL_DB_DRIVER', 'mysql'),
            'url' => env('CENTRAL_DB_URL'),
            'host' => env('CENTRAL_DB_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('CENTRAL_DB_PORT', env('DB_PORT', '3306')),
            'database' => env('CENTRAL_DB_DATABASE', env('DB_DATABASE', 'laravel')),
            'timezone' => '+00:00',
            'username' => env('CENTRAL_DB_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('CENTRAL_DB_PASSWORD', env('DB_PASSWORD', '')),
            'unix_socket' => env('CENTRAL_DB_SOCKET', env('DB_SOCKET', '')),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
                PDO::ATTR_TIMEOUT => (int) env('DB_CONNECT_TIMEOUT', 5),
            ]) : [],
        ],

        // Stable advisory-lock session shared by provisioning and schema deploys.
        // This account needs connect/USAGE only and no table privileges.
        'tenant_lifecycle_lock' => [
            'driver' => env('TENANT_LIFECYCLE_LOCK_DB_DRIVER', 'mysql'),
            'host' => env('TENANT_LIFECYCLE_LOCK_DB_HOST'),
            'port' => env('TENANT_LIFECYCLE_LOCK_DB_PORT', '3306'),
            'database' => env('TENANT_LIFECYCLE_LOCK_DB_DATABASE'),
            'username' => env('TENANT_LIFECYCLE_LOCK_DB_USERNAME'),
            'password' => env('TENANT_LIFECYCLE_LOCK_DB_PASSWORD'),
            'unix_socket' => env('TENANT_LIFECYCLE_LOCK_DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        // Cutover reads use a separate session and a SELECT-only production
        // account. A URL is intentionally unsupported.
        'legacy_copy_source' => [
            'driver' => env('LEGACY_COPY_SOURCE_DB_DRIVER', 'mysql'),
            'host' => env(
                'LEGACY_COPY_SOURCE_DB_HOST',
                $legacyCopyTestingFallback ? env('CENTRAL_DB_HOST', env('DB_HOST')) : null,
            ),
            'port' => env(
                'LEGACY_COPY_SOURCE_DB_PORT',
                $legacyCopyTestingFallback ? env('CENTRAL_DB_PORT', env('DB_PORT', '3306')) : '3306',
            ),
            'database' => env(
                'LEGACY_COPY_SOURCE_DB_DATABASE',
                $legacyCopyTestingFallback ? env('CENTRAL_DB_DATABASE', env('DB_DATABASE')) : null,
            ),
            'username' => env(
                'LEGACY_COPY_SOURCE_DB_USERNAME',
                $legacyCopyTestingFallback ? env('CENTRAL_DB_USERNAME', env('DB_USERNAME')) : null,
            ),
            'password' => env(
                'LEGACY_COPY_SOURCE_DB_PASSWORD',
                $legacyCopyTestingFallback ? env('CENTRAL_DB_PASSWORD', env('DB_PASSWORD')) : null,
            ),
            'unix_socket' => env('LEGACY_COPY_SOURCE_DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        // Stancl clones this transport-only connection and replaces the database,
        // username, and password from the fail-closed tenant credential resolver.
        // Never add a URL or shared runtime account to this template.
        'tenant_template' => [
            'driver' => env('TENANT_RUNTIME_DB_DRIVER', 'mysql'),
            'host' => env('TENANT_RUNTIME_DB_HOST'),
            'port' => env('TENANT_RUNTIME_DB_PORT', '3306'),
            'database' => null,
            'username' => null,
            'password' => null,
            'unix_socket' => env('TENANT_RUNTIME_DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        // Present in every image but intentionally unusable without the
        // profile-gated provisioning environment file.
        'tenant_provisioner' => [
            'driver' => env('TENANT_PROVISIONER_DB_DRIVER', 'mysql'),
            'host' => env('TENANT_PROVISIONER_DB_HOST'),
            'port' => env('TENANT_PROVISIONER_DB_PORT', '3306'),
            'database' => env('TENANT_PROVISIONER_DB_DATABASE', 'mysql'),
            'username' => env('TENANT_PROVISIONER_DB_USERNAME'),
            'password' => env('TENANT_PROVISIONER_DB_PASSWORD'),
            'unix_socket' => env('TENANT_PROVISIONER_DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        // Session fencing is isolated from account and schema management.
        // This account has PROCESS and CONNECTION_ADMIN only.
        'tenant_session_reaper' => [
            'driver' => env('TENANT_SESSION_REAPER_DB_DRIVER', 'mysql'),
            'host' => env(
                'TENANT_SESSION_REAPER_DB_HOST',
                $legacyCopyTestingFallback ? env('TENANT_PROVISIONER_DB_HOST') : null,
            ),
            'port' => env('TENANT_SESSION_REAPER_DB_PORT', '3306'),
            'database' => null,
            'username' => env(
                'TENANT_SESSION_REAPER_DB_USERNAME',
                $legacyCopyTestingFallback ? env('TENANT_PROVISIONER_DB_USERNAME') : null,
            ),
            'password' => env(
                'TENANT_SESSION_REAPER_DB_PASSWORD',
                $legacyCopyTestingFallback ? env('TENANT_PROVISIONER_DB_PASSWORD') : null,
            ),
            'unix_socket' => env('TENANT_SESSION_REAPER_DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? [
                PDO::ATTR_TIMEOUT => (int) env('DB_CONNECT_TIMEOUT', 5),
            ] : [],
        ],

        // Schema-only account. TenantMigrationRunner replaces the database
        // dynamically after validating a canonical tenant identifier.
        'tenant_migration' => [
            'driver' => env('TENANT_MIGRATION_DB_DRIVER', 'mysql'),
            'host' => env('TENANT_MIGRATION_DB_HOST'),
            'port' => env('TENANT_MIGRATION_DB_PORT', '3306'),
            'database' => null,
            'username' => env('TENANT_MIGRATION_DB_USERNAME'),
            'password' => env('TENANT_MIGRATION_DB_PASSWORD'),
            'unix_socket' => env('TENANT_MIGRATION_DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 2.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 2.0),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 2.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 2.0),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
