<?php

declare(strict_types=1);

namespace App\Actions\Testing;

use App\Actions\Tenancy\ProvisionTenant;
use App\Enums\ProvisioningWorkflow;
use App\Enums\TenantDatabaseOwnerKind;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use LogicException;
use RuntimeException;
use Throwable;

final class BrowserFixtureManager
{
    private const CENTRAL_DATABASE = 'magjp_browser';

    private const TENANT_ID = 'browser-e2e';

    private const TENANT_DOMAIN = 'browser-e2e.localhost';

    private const ATTEMPT_ID = '00000000-0000-4000-8000-000000000042';

    private const TENANT_DATABASE = 'tenant_browser-e2e';

    public function __construct(
        private readonly Kernel $console,
        private readonly ProvisionTenant $provisionTenant,
        private readonly TenantDatabaseOwnershipMarker $ownershipMarker,
    ) {}

    public function assertSafe(): void
    {
        $appContainerIp = $this->appContainerIp();

        $this->assertIsolatedStackConfiguration($appContainerIp);

        if (! app()->environment('browser')
            || config('browser-testing.enabled') !== true
            || config('browser-testing.central_database') !== self::CENTRAL_DATABASE
            || config('browser-testing.tenant_id') !== self::TENANT_ID
            || config('browser-testing.tenant_domain') !== self::TENANT_DOMAIN
            || config('browser-testing.attempt_id') !== self::ATTEMPT_ID
            || config('tenancy.database.prefix') !== 'tenant_'
            || config('app.central_domain') !== 'localhost'
            || config('tenancy.runtime_account_host') !== $appContainerIp
        ) {
            throw new LogicException('Browser fixture safety configuration is invalid.');
        }

        foreach (['TEST_TOKEN', 'PARATEST', 'LARAVEL_PARALLEL_TESTING'] as $parallelVariable) {
            $value = getenv($parallelVariable);
            if ($value !== false && $value !== '') {
                throw new LogicException('Browser fixtures cannot run in parallel.');
            }
        }

        foreach ([
            'central',
            'tenant_provisioner',
            'tenant_lifecycle_lock',
            'tenant_migration',
            'tenant_template',
        ] as $connection) {
            if (config("database.connections.{$connection}.driver") !== 'mysql'
                || config("database.connections.{$connection}.host") !== 'mysql'
                || (int) config("database.connections.{$connection}.port") !== 3306
            ) {
                throw new LogicException(
                    "Browser fixtures require isolated MySQL connection [{$connection}].",
                );
            }
        }

        if (! blank(config('database.connections.central.url'))
            || config('database.connections.central.database') !== self::CENTRAL_DATABASE
            || config('database.connections.tenant_provisioner.database') !== 'mysql'
            || DB::connection('central')->getDatabaseName() !== self::CENTRAL_DATABASE
        ) {
            throw new LogicException('Browser fixtures require the dedicated central database.');
        }

        $database = MySqlTenantIdentifier::databaseNameFor(
            new Tenant(['id' => self::TENANT_ID]),
        );

        if (! hash_equals(self::TENANT_DATABASE, $database)) {
            throw new LogicException('Browser tenant database name is not canonical.');
        }
    }

    /**
     * @return array{central_database: string, tenant_database: string, tenant_domain: string}
     */
    public function prepare(): array
    {
        $this->assertSafe();

        return $this->withLock(function (): array {
            $this->assertSafe();
            $this->removeExistingTenantFixture();
            $this->migrateFreshCentral();
            $this->createCentralAdministrator();
            $this->ensureBackupReaderAccount();

            [$tenant, $attempt] = $this->createProvisioningAttempt();
            $this->writeManifest($attempt, 'provisioning');

            $this->provisionTenant->provision(
                (string) $attempt->getKey(),
                (int) $attempt->run_generation,
            );

            $tenant = $tenant->fresh();
            if ($tenant->status !== 'active'
                || ! $tenant->domains()->where('domain', self::TENANT_DOMAIN)->exists()
            ) {
                throw new RuntimeException('Browser tenant provisioning did not activate.');
            }

            $this->seedTenantData($tenant);
            $this->writeManifest($attempt->fresh(), 'ready');

            return [
                'central_database' => self::CENTRAL_DATABASE,
                'tenant_database' => self::TENANT_DATABASE,
                'tenant_domain' => self::TENANT_DOMAIN,
            ];
        });
    }

    public function cleanup(): void
    {
        $this->assertSafe();

        $this->withLock(function (): void {
            $this->assertSafe();
            $this->removeExistingTenantFixture();
            $this->migrateFreshCentral();
            File::delete($this->manifestPath());
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withLock(callable $callback): mixed
    {
        $connection = DB::connection('tenant_provisioner');
        $lockName = (string) config('browser-testing.lock_name');
        $acquired = $connection->selectOne(
            'SELECT GET_LOCK(?, 0) AS acquired',
            [$lockName],
        );

        if ((int) ($acquired->acquired ?? 0) !== 1) {
            throw new RuntimeException('Another browser fixture operation is running.');
        }

        try {
            return $callback();
        } finally {
            try {
                $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            } finally {
                DB::purge('tenant_provisioner');
            }
        }
    }

    private function removeExistingTenantFixture(): void
    {
        $this->assertSafe();

        if (! $this->tenantDatabaseExists()) {
            $this->dropRuntimeAccount();

            return;
        }

        $manifest = $this->readAndValidateManifest();
        $tenant = new Tenant(['id' => self::TENANT_ID]);

        $this->ownershipMarker->assertOwnedBy(
            DB::connection('tenant_provisioner'),
            $tenant,
            TenantDatabaseOwnerKind::Provisioning,
            $manifest['attempt_id'],
        );

        if (tenancy()->initialized) {
            tenancy()->end();
        }

        DB::purge('tenant');
        $this->dropRuntimeAccount();
        DB::connection('tenant_provisioner')->statement(
            'DROP DATABASE '.MySqlTenantIdentifier::quoteIdentifier(self::TENANT_DATABASE),
        );
    }

    private function tenantDatabaseExists(): bool
    {
        return DB::connection('tenant_provisioner')->selectOne(
            'SELECT 1 AS present FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ? LIMIT 1',
            [self::TENANT_DATABASE],
        ) !== null;
    }

    private function dropRuntimeAccount(): void
    {
        $this->assertSafe();

        $connection = DB::connection('tenant_provisioner');
        $username = MySqlTenantIdentifier::runtimeUsernameForTenantId(self::TENANT_ID);
        $host = $this->appContainerIp();
        $account = $connection->getPdo()->quote($username)
            .'@'.$connection->getPdo()->quote($host);

        $connection->unprepared("DROP USER IF EXISTS {$account}");
    }

    private function migrateFreshCentral(): void
    {
        $this->assertSafe();

        $exitCode = $this->console->call('migrate:fresh', [
            '--database' => 'central',
            '--force' => true,
            '--no-interaction' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException('Central browser database migration failed.');
        }
    }

    private function createCentralAdministrator(): void
    {
        $credentials = $this->credentials();

        DB::connection('central')->transaction(function () use ($credentials): void {
            CentralUser::query()->create([
                'name' => $credentials['super_admin']['name'],
                'email' => $credentials['super_admin']['email'],
                'password' => Hash::make($credentials['password']),
                'role' => 'super_admin',
                'is_active' => true,
            ]);
        });
    }

    private function ensureBackupReaderAccount(): void
    {
        $this->assertSafe();

        $connection = DB::connection('tenant_provisioner');
        $account = $connection->getPdo()->quote('backup_reader')
            .'@'.$connection->getPdo()->quote($this->appContainerIp());
        $password = $connection->getPdo()->quote(bin2hex(random_bytes(32)));

        $connection->unprepared(
            "CREATE USER IF NOT EXISTS {$account} IDENTIFIED BY {$password}",
        );
    }

    /**
     * @return array{Tenant, TenantProvisioningAttempt}
     */
    private function createProvisioningAttempt(): array
    {
        $credentials = $this->credentials();

        return DB::connection('central')->transaction(function () use ($credentials): array {
            $tenant = Tenant::query()->create([
                'id' => self::TENANT_ID,
                'shop_name' => 'CircuitCare Electronics',
                'owner_name' => $credentials['shop_admin']['name'],
                'email' => $credentials['shop_admin']['email'],
                'phone_number' => '09171234567',
                'business_address' => 'Mabini Street, Quezon City',
                'username' => 'circuitcare',
                'status' => 'pending',
                'requested_status' => 'active',
            ]);

            $attempt = TenantProvisioningAttempt::startForTenant(
                $tenant,
                1,
                'active',
                Hash::make($credentials['password']),
                ProvisioningWorkflow::Provisioning,
                self::ATTEMPT_ID,
            );

            $tenant->forceFill([
                'current_provisioning_attempt_id' => $attempt->getKey(),
            ])->save();

            return [$tenant, $attempt];
        });
    }

    private function seedTenantData(Tenant $tenant): void
    {
        $credentials = $this->credentials();
        tenancy()->initialize($tenant->fresh());

        try {
            DB::connection('tenant')->transaction(function () use ($credentials): void {
                $connection = DB::connection('tenant');
                $now = now();
                $password = Hash::make($credentials['password']);

                $administratorId = (int) $connection->table('users')
                    ->where('email', $credentials['shop_admin']['email'])
                    ->value('id');

                if ($administratorId < 1) {
                    throw new RuntimeException('Provisioned shop administrator is missing.');
                }

                $connection->table('users')->insert([
                    [
                        'id' => 2,
                        'name' => $credentials['cashier']['name'],
                        'email' => $credentials['cashier']['email'],
                        'email_verified_at' => $now,
                        'password' => $password,
                        'role' => 'cashier',
                        'is_active' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    [
                        'id' => 3,
                        'name' => $credentials['technician']['name'],
                        'email' => $credentials['technician']['email'],
                        'email_verified_at' => $now,
                        'password' => $password,
                        'role' => 'technician',
                        'is_active' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                ]);

                $connection->table('categories')->insert([
                    'id' => 1,
                    'name' => 'Repair parts',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $connection->table('products')->insert([
                    [
                        'id' => 1,
                        'category_id' => 1,
                        'sku' => 'MAGJP-SCR-001',
                        'name' => 'Universal phone screen',
                        'price' => 1299.00,
                        'cost' => 780.00,
                        'stock' => 24,
                        'low_stock_threshold' => 5,
                        'uom' => 'Piece',
                        'alt_factor' => 1,
                        'is_active' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    [
                        'id' => 2,
                        'category_id' => 1,
                        'sku' => 'MAGJP-CBL-002',
                        'name' => 'USB-C charging cable',
                        'price' => 349.00,
                        'cost' => 145.00,
                        'stock' => 3,
                        'low_stock_threshold' => 5,
                        'uom' => 'Piece',
                        'alt_factor' => 1,
                        'is_active' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    [
                        'id' => 3,
                        'category_id' => 1,
                        'sku' => 'MAGJP-BAT-003',
                        'name' => 'Replacement battery',
                        'price' => 899.00,
                        'cost' => 510.00,
                        'stock' => 12,
                        'low_stock_threshold' => 4,
                        'uom' => 'Piece',
                        'alt_factor' => 1,
                        'is_active' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                ]);

                $connection->table('customers')->insert([
                    'id' => 1,
                    'name' => 'Andrea Lim',
                    'contact_number' => '09181234567',
                    'email' => 'andrea.lim@example.test',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $connection->table('sales')->insert([
                    'id' => 1,
                    'cashier_id' => 2,
                    'customer_id' => 1,
                    'subtotal' => 1299.00,
                    'discount_amount' => 0,
                    'vat_amount' => 155.88,
                    'total_amount' => 1454.88,
                    'amount_paid' => 1500.00,
                    'change_amount' => 45.12,
                    'payment_method' => 'cash',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $connection->table('sale_items')->insert([
                    'id' => 1,
                    'sale_id' => 1,
                    'product_id' => 1,
                    'name' => 'Universal phone screen',
                    'uom' => 'Piece',
                    'quantity' => 1,
                    'unit_price' => 1299.00,
                    'line_total' => 1299.00,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $connection->table('stock_logs')->insert([
                    'id' => 1,
                    'product_id' => 1,
                    'action_by' => 2,
                    'old_stock' => 25,
                    'new_stock' => 24,
                    'qty_changed' => -1,
                    'action_type' => 'sale',
                    'note' => 'Browser fixture sale',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $connection->table('repair_jobs')->insert([
                    [
                        'id' => 1,
                        'technician_id' => 3,
                        'customer_id' => 1,
                        'device' => 'Samsung Galaxy A54',
                        'issue_description' => 'Cracked display',
                        'status' => 'pending',
                        'estimated_cost' => 1800.00,
                        'final_cost' => null,
                        'technician_notes' => null,
                        'completed_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    [
                        'id' => 2,
                        'technician_id' => 3,
                        'customer_id' => 1,
                        'device' => 'iPhone 12',
                        'issue_description' => 'Battery drains quickly',
                        'status' => 'in_progress',
                        'estimated_cost' => 1500.00,
                        'final_cost' => null,
                        'technician_notes' => 'Battery health confirmed below service threshold.',
                        'completed_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    [
                        'id' => 3,
                        'technician_id' => 3,
                        'customer_id' => 1,
                        'device' => 'Lenovo IdeaPad 3',
                        'issue_description' => 'No power',
                        'status' => 'completed',
                        'estimated_cost' => 2200.00,
                        'final_cost' => 2100.00,
                        'technician_notes' => 'Charging circuit replaced and tested.',
                        'completed_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                ]);

                $counts = [
                    'users' => $connection->table('users')->count(),
                    'products' => $connection->table('products')->count(),
                    'customers' => $connection->table('customers')->count(),
                    'sales' => $connection->table('sales')->count(),
                    'repair_jobs' => $connection->table('repair_jobs')->count(),
                ];

                if ($counts !== [
                    'users' => 3,
                    'products' => 3,
                    'customers' => 1,
                    'sales' => 1,
                    'repair_jobs' => 3,
                ]) {
                    throw new RuntimeException('Browser tenant fixture verification failed.');
                }
            });
        } finally {
            tenancy()->end();
        }
    }

    /**
     * @param  'provisioning'|'ready'  $state
     */
    private function writeManifest(TenantProvisioningAttempt $attempt, string $state): void
    {
        $manifest = [
            'version' => 1,
            'state' => $state,
            'central_database' => self::CENTRAL_DATABASE,
            'tenant_id' => self::TENANT_ID,
            'tenant_database' => self::TENANT_DATABASE,
            'tenant_domain' => self::TENANT_DOMAIN,
            'attempt_id' => (string) $attempt->getKey(),
            'run_generation' => (int) $attempt->run_generation,
            'updated_at' => now()->toIso8601String(),
        ];
        $path = $this->manifestPath();

        File::ensureDirectoryExists(dirname($path));
        File::put(
            $path,
            json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL,
            true,
        );
    }

    /**
     * @return array{
     *     version: int,
     *     central_database: string,
     *     tenant_id: string,
     *     tenant_database: string,
     *     tenant_domain: string,
     *     attempt_id: string
     * }
     */
    private function readAndValidateManifest(): array
    {
        $path = $this->manifestPath();
        if (! File::isFile($path)) {
            throw new LogicException('Browser fixture ownership manifest is missing.');
        }

        try {
            $manifest = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new LogicException('Browser fixture ownership manifest is invalid.');
        }

        if (! is_array($manifest)
            || ($manifest['version'] ?? null) !== 1
            || ($manifest['central_database'] ?? null) !== self::CENTRAL_DATABASE
            || ($manifest['tenant_id'] ?? null) !== self::TENANT_ID
            || ($manifest['tenant_database'] ?? null) !== self::TENANT_DATABASE
            || ($manifest['tenant_domain'] ?? null) !== self::TENANT_DOMAIN
            || ($manifest['attempt_id'] ?? null) !== self::ATTEMPT_ID
        ) {
            throw new LogicException('Browser fixture ownership manifest does not match.');
        }

        return $manifest;
    }

    private function manifestPath(): string
    {
        return (string) config('browser-testing.manifest_path');
    }

    private function appContainerIp(): string
    {
        $appContainerIp = config('browser-testing.app_container_ip');

        if (! is_string($appContainerIp)
            || preg_match(
                '/\A172\.30\.(?:0|[1-9][0-9]?|1[0-9]{2}|2[0-4][0-9]|25[0-4])\.10\z/',
                $appContainerIp,
            ) !== 1
        ) {
            throw new LogicException('Browser fixture application container IP is invalid.');
        }

        return $appContainerIp;
    }

    private function assertIsolatedStackConfiguration(string $appContainerIp): void
    {
        $project = config('browser-testing.compose_project');
        $image = config('browser-testing.app_image');
        $volume = config('browser-testing.mysql_volume');
        $subnet = config('browser-testing.subnet');
        $mysqlIp = config('browser-testing.mysql_container_ip');
        $redisIp = config('browser-testing.redis_container_ip');
        $port = config('browser-testing.app_port');
        $baseUrl = config('browser-testing.base_url');
        $tenantUrl = config('browser-testing.tenant_url');

        if (! is_string($project)
            || preg_match('/\Amagjp(?:-[a-z0-9]+)*-browser\z/', $project) !== 1
            || ! is_string($image)
            || ! hash_equals("{$project}-app", $image)
            || ! is_string($volume)
            || ! hash_equals("{$project}-mysql", $volume)
            || ! is_string($subnet)
            || preg_match('/\A172\.30\.(\d{1,3})\.0\/24\z/', $subnet, $matches) !== 1
        ) {
            throw new LogicException('Browser fixture Docker resource configuration is invalid.');
        }

        $octet = (int) $matches[1];
        if ($octet > 254
            || ! is_string($mysqlIp)
            || ! is_string($redisIp)
            || ! hash_equals("172.30.{$octet}.10", $appContainerIp)
            || ! hash_equals("172.30.{$octet}.20", $mysqlIp)
            || ! hash_equals("172.30.{$octet}.30", $redisIp)
            || filter_var($port, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1024, 'max_range' => 65535],
            ]) === false
            || ! is_string($baseUrl)
            || ! is_string($tenantUrl)
            || ! hash_equals("http://localhost:{$port}", $baseUrl)
            || ! hash_equals("http://browser-e2e.localhost:{$port}", $tenantUrl)
        ) {
            throw new LogicException('Browser fixture Docker network configuration is invalid.');
        }
    }

    /**
     * @return array{
     *     password: string,
     *     super_admin: array{name: string, email: string},
     *     shop_admin: array{name: string, email: string},
     *     cashier: array{name: string, email: string},
     *     technician: array{name: string, email: string}
     * }
     */
    private function credentials(): array
    {
        $credentials = config('browser-testing.credentials');

        if (! is_array($credentials)
            || ! is_string($credentials['password'] ?? null)
            || mb_strlen($credentials['password']) < 12
        ) {
            throw new LogicException('Browser fixture credentials are invalid.');
        }

        foreach (['super_admin', 'shop_admin', 'cashier', 'technician'] as $role) {
            $name = $credentials[$role]['name'] ?? null;
            $email = $credentials[$role]['email'] ?? null;

            if (! is_string($name)
                || trim($name) === ''
                || ! is_string($email)
                || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            ) {
                throw new LogicException("Browser fixture credentials for [{$role}] are invalid.");
            }
        }

        return $credentials;
    }
}
