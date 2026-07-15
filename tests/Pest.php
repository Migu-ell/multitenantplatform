<?php

use App\Actions\Tenancy\ProvisionTenant;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
    ->in('Feature');

beforeEach(function (): void {
    // Feature tests render Blade views but should not require a concurrently
    // running Vite development server or a checked-in production manifest.
    $this->withoutVite();
})->in('Feature');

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
 * Provision a real MySQL tenant database for an integration test.
 *
 * The test environment uses an isolated database prefix and root credentials
 * scoped to the disposable Compose MySQL service.
 */
function provisionTestTenant(string $id, string $domain, array $overrides = []): array
{
    $database = config('tenancy.database.prefix').$id.config('tenancy.database.suffix');
    $quoted = '`'.str_replace('`', '``', $database).'`';
    DB::connection('central')->statement("DROP DATABASE IF EXISTS {$quoted}");
    $GLOBALS['provisioned_test_tenant_databases'][$database] = true;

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

    // Integration-test helper deliberately executes the privileged action
    // inline; production HTTP code can reach it only through the queued job.
    $tenant = app(ProvisionTenant::class)->provision($tenant, Hash::make($password));

    tenancy()->initialize($tenant);
    $admin = User::query()->where('email', $tenant->email)->firstOrFail();
    tenancy()->end();

    return [$tenant, $admin, $password];
}

function initializeTestTenant(Tenant $tenant): void
{
    if (tenancy()->initialized) {
        tenancy()->end();
    }

    tenancy()->initialize($tenant->fresh());
}

afterEach(function (): void {
    if (tenancy()->initialized) {
        tenancy()->end();
    }

    foreach (array_keys($GLOBALS['provisioned_test_tenant_databases'] ?? []) as $database) {
        $quoted = '`'.str_replace('`', '``', $database).'`';
        DB::purge('tenant');
        DB::connection('central')->statement("DROP DATABASE IF EXISTS {$quoted}");
    }

    $GLOBALS['provisioned_test_tenant_databases'] = [];

    $tenantIds = array_keys($GLOBALS['provisioned_test_tenant_ids'] ?? []);
    if ($tenantIds !== []) {
        Tenant::query()->whereIn('id', $tenantIds)->delete();
    }
    $GLOBALS['provisioned_test_tenant_ids'] = [];
})->in('Feature');
