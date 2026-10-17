<?php

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningStage;
use App\Enums\TenantDatabaseOwnerKind;
use App\Models\Tenant;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantProvisioningAttempt;
use App\Models\TenantSchemaDeployment;
use App\Models\User;
use App\Services\Tenancy\TenantSchemaDeploymentRecorder;
use App\Support\Tenancy\DestructiveTenantTestGuard;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\MySqlRuntimeAccountManager;
use App\Tenancy\MySqlTenantProvisioningLock;
use App\Tenancy\SafeMySqlDatabaseManager;
use App\Tenancy\ScopedIssuedTenantConnection;
use App\Tenancy\TenantDatabaseOwnershipMarker;
use App\Tenancy\TenantMigrationRunner;
use App\Tenancy\TenantRuntimeCredentialIssuer;
use App\Tenancy\TenantRuntimePrivilegeVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Stancl\Tenancy\Tenancy;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->in('Feature')
    ->beforeEach(function (): void {
        // Boot package features before swapping Vite so tenant middleware
        // cannot replace Laravel's test double during the request.
        app(Tenancy::class);

        // Feature tests render Blade views but should not require a concurrently
        // running Vite development server or a checked-in production manifest.
        $this->withoutVite();
        // Business workflow tests isolate their authorization from policy renewal.
        // TermsAcceptanceTest explicitly enables and exercises the real gate.
        config()->set('legal.require_terms_acceptance', false);
        config()->set('password_codes.store', 'array');
    })
    ->afterEach(function (): void {
        cleanupProvisionedTestTenants();
    });

uses(RefreshDatabase::class)
    ->beforeEach(function (): void {
        ensureTestBackupReaderAccountExists();
    })
    ->in('Feature/Tenancy');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Production creates this account through grant reconciliation before any
 * provisioning worker starts. The disposable Sail test database has no such
 * boot phase, so create only the account; production code still grants each
 * canonical tenant schema explicitly and remains fail-closed.
 */
function ensureTestBackupReaderAccountExists(): void
{
    if (isset($GLOBALS['test_backup_reader_account_ready'])) {
        return;
    }

    assertDestructiveTestEnvironment();
    $connection = DB::connection('tenant_provisioner');
    $host = (string) config('tenancy.runtime_account_host');
    TenantDatabaseCredential::assertRuntimeAccountHost($host);
    $account = $connection->getPdo()->quote('backup_reader')
        .'@'.$connection->getPdo()->quote($host);
    $password = $connection->getPdo()->quote(bin2hex(random_bytes(32)));

    $connection->unprepared("CREATE USER IF NOT EXISTS {$account} IDENTIFIED BY {$password}");
    $GLOBALS['test_backup_reader_account_ready'] = true;
}

/**
 * Provision a real MySQL tenant database for an integration test.
 *
 * The test environment uses an isolated database prefix and root credentials
 * scoped to the disposable Compose MySQL service.
 */
function provisionTestTenant(string $id, string $domain, array $overrides = []): array
{
    $database = MySqlTenantIdentifier::databaseNameFor(new Tenant(['id' => $id]));
    $quoted = quoteTestTenantDatabase($database);
    DB::connection('tenant_provisioner')->statement("DROP DATABASE IF EXISTS {$quoted}");
    $GLOBALS['provisioned_test_tenant_databases'][$id] = true;

    $password = $overrides['password'] ?? 'password';
    $requestedStatus = $overrides['status'] ?? 'active';
    $tenant = Tenant::query()->create([
        'id' => $id,
        'shop_name' => $overrides['shop_name'] ?? "Test {$id}",
        'owner_name' => $overrides['owner_name'] ?? 'Test Owner',
        'email' => $overrides['email'] ?? "admin@{$domain}",
        'phone_number' => '09171234567',
        'status' => 'pending',
        'requested_status' => $requestedStatus,
    ]);
    $GLOBALS['provisioned_test_tenant_ids'][(string) $tenant->getTenantKey()] = true;
    $tenant->domains()->create(['domain' => $domain]);

    $attempt = TenantProvisioningAttempt::startForTenant(
        $tenant,
        1,
        $requestedStatus,
        Hash::make($password),
    );
    $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Migrated,
        'claimed_at' => now(),
        'database_created_at' => now(),
        'migrated_at' => now(),
    ])->save();

    $manager = app(SafeMySqlDatabaseManager::class);
    $manager->setConnection('tenant_provisioner');
    $manager->createDatabase($tenant);
    app(TenantDatabaseOwnershipMarker::class)->create(
        DB::connection('tenant_provisioner'),
        $tenant,
        TenantDatabaseOwnerKind::Provisioning,
        (string) $attempt->getKey(),
    );
    app(TenantMigrationRunner::class)->migrate($tenant);

    $credential = app(TenantRuntimeCredentialIssuer::class)->issueFor($tenant, $attempt);
    $GLOBALS['provisioned_test_tenant_runtime_accounts'][$tenant->getTenantKey()] = true;
    app(MySqlRuntimeAccountManager::class)->grant($tenant, $credential);
    $attempt->forceFill([
        'stage' => ProvisioningStage::RuntimeGranted,
        'runtime_granted_at' => now(),
    ])->save();

    app(MySqlTenantProvisioningLock::class)->run(
        $tenant,
        fn () => app(ScopedIssuedTenantConnection::class)->runForRunning(
            $tenant,
            $attempt,
            $credential,
            fn (string $connectionName) => DB::connection($connectionName)
                ->table('users')
                ->insert([
                    'name' => $tenant->owner_name,
                    'email' => $tenant->email,
                    'password' => (string) $attempt->admin_password_hash,
                    'role' => 'shop_admin',
                    'is_active' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]),
        ),
    );

    $attempt->forceFill([
        'stage' => ProvisioningStage::AdminCreated,
        'admin_created_at' => now(),
    ])->save();
    app(TenantRuntimePrivilegeVerifier::class)->verify($tenant, $credential);
    app(TenantSchemaDeploymentRecorder::class)->record(
        $tenant,
        $attempt,
    );
    $completedAt = now();
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Succeeded,
        'stage' => ProvisioningStage::Verified,
        'verified_at' => $completedAt,
        'completed_at' => $completedAt,
    ])->save();

    $tenant->forceFill([
        'status' => $requestedStatus,
        'provisioned_at' => $completedAt,
    ])->save();

    $admin = null;
    if ($requestedStatus === 'active') {
        tenancy()->initialize($tenant);
        $admin = User::query()->where('email', $tenant->email)->firstOrFail();
        tenancy()->end();
    }

    return [$tenant, $admin, $password];
}

function initializeTestTenant(Tenant $tenant): void
{
    if (tenancy()->initialized) {
        tenancy()->end();
    }

    tenancy()->initialize($tenant->fresh());
}

function quoteTestTenantDatabase(string $database): string
{
    assertDestructiveTestEnvironment();

    MySqlTenantIdentifier::assertDatabaseName($database);

    return MySqlTenantIdentifier::quoteIdentifier($database);
}

function assertDestructiveTestEnvironment(): void
{
    DestructiveTenantTestGuard::assertSafe();
}

function cleanupProvisionedTestTenants(): void
{
    $firstException = null;

    try {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
    } catch (Throwable $exception) {
        $firstException = $exception;
    }

    foreach (array_keys($GLOBALS['provisioned_test_tenant_runtime_accounts'] ?? []) as $tenantId) {
        try {
            $credential = TenantDatabaseCredential::query()->find($tenantId);
            if ($credential !== null) {
                app(MySqlRuntimeAccountManager::class)->dropForTesting($credential);
            }
        } catch (Throwable $exception) {
            $firstException ??= $exception;
        }
    }

    $GLOBALS['provisioned_test_tenant_runtime_accounts'] = [];

    foreach (array_keys($GLOBALS['provisioned_test_tenant_databases'] ?? []) as $tenantId) {
        try {
            $database = MySqlTenantIdentifier::databaseNameFor(new Tenant(['id' => $tenantId]));
            $quoted = quoteTestTenantDatabase($database);
            DB::purge('tenant');
            DB::connection('tenant_provisioner')->statement("DROP DATABASE IF EXISTS {$quoted}");
        } catch (Throwable $exception) {
            $firstException ??= $exception;
        }
    }

    $GLOBALS['provisioned_test_tenant_databases'] = [];

    $tenantIds = array_keys($GLOBALS['provisioned_test_tenant_ids'] ?? []);
    if ($tenantIds !== []) {
        try {
            assertDestructiveTestEnvironment();
            if (\Illuminate\Support\Facades\Schema::connection('central')->hasTable('tenant_activity_logs')) {
                DB::connection('central')->table('tenant_activity_logs')->whereIn('tenant_id', $tenantIds)->delete();
            }
        } catch (Throwable $exception) {
            $firstException ??= $exception;
        }

        try {
            TenantSchemaDeployment::query()->whereIn('tenant_id', $tenantIds)->delete();
        } catch (Throwable $exception) {
            $firstException ??= $exception;
        }

        try {
            TenantDatabaseCredential::query()->whereIn('tenant_id', $tenantIds)->delete();
        } catch (Throwable $exception) {
            $firstException ??= $exception;
        }

        try {
            Tenant::query()->whereIn('id', $tenantIds)->update(['current_provisioning_attempt_id' => null]);
        } catch (Throwable $exception) {
            $firstException ??= $exception;
        }

        try {
            TenantProvisioningAttempt::query()->whereIn('tenant_id', $tenantIds)->delete();
        } catch (Throwable $exception) {
            $firstException ??= $exception;
        }

        try {
            Tenant::query()->whereIn('id', $tenantIds)->delete();
        } catch (Throwable $exception) {
            $firstException ??= $exception;
        }
    }

    $GLOBALS['provisioned_test_tenant_ids'] = [];

    if ($firstException !== null) {
        throw $firstException;
    }
}
