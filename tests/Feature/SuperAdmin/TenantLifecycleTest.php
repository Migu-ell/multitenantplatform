<?php

use App\Enums\ProvisioningAttemptState;
use App\Models\CentralUser;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function lifecycleAdmin(string $role = 'super_admin'): CentralUser
{
    return CentralUser::create([
        'name' => 'Lifecycle Admin', 'email' => $role.'-lifecycle@example.test',
        'password' => 'password', 'role' => $role, 'is_active' => true,
    ]);
}

function lifecycleTenant(string $id): Tenant
{
    return Tenant::create([
        'id' => $id, 'shop_name' => 'Shop '.$id, 'owner_name' => 'Owner '.$id,
        'email' => $id.'@example.test', 'status' => 'inactive',
        'requested_status' => 'inactive',
    ]);
}

test('activate requires a super admin and a ready inactive tenant', function (): void {
    $tenant = lifecycleTenant('lifecycle-guard');

    $this->post(route('admin.tenants.activate', $tenant))->assertRedirect(route('admin.login'));
    $staff = lifecycleAdmin('cashier');
    $this->actingAs($staff, 'central')->withSession(['password_hash_central' => $staff->password])
        ->post(route('admin.tenants.activate', $tenant))->assertForbidden();

    $admin = lifecycleAdmin();
    $this->actingAs($admin, 'central')->withSession(['password_hash_central' => $admin->password])
        ->post(route('admin.tenants.activate', $tenant))
        ->assertSessionHasErrors('tenant_activation');
    expect($tenant->fresh()->status)->toBe('inactive')
        ->and($tenant->fresh()->requested_status)->toBe('inactive');

    $attempt = TenantProvisioningAttempt::startForTenant($tenant, 1, 'inactive', Hash::make('password'));
    $tenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()])->save();
    $this->post(route('admin.tenants.activate', $tenant))->assertSessionHasErrors('tenant_activation');
    expect($tenant->fresh()->status)->toBe('inactive');

    $attempt->forceFill(['state' => ProvisioningAttemptState::Running])->save();
    $this->post(route('admin.tenants.activate', $tenant))->assertSessionHasErrors('tenant_activation');
    expect($tenant->fresh()->status)->toBe('inactive');
});

test('delete and restore preserve tenant database product domain and activity before gated reactivation', function (): void {
    ensureTestBackupReaderAccountExists();
    [$tenant] = provisionTestTenant('lifecycle-retained', 'lifecycle-retained.test');
    $admin = lifecycleAdmin();
    initializeTestTenant($tenant);
    Product::create(['sku' => 'LIFECYCLE-KEEP', 'name' => 'Retained product', 'price' => '25.00', 'stock' => 3]);
    tenancy()->end();
    DB::connection('central')->table('tenant_activity_logs')->insert([
        'tenant_id' => $tenant->id, 'actor_id' => 42, 'actor_name' => 'Synthetic Cashier',
        'actor_role' => 'cashier', 'category' => 'sales', 'action' => 'Recorded sale',
        'route_name' => 'app.sales.store', 'outcome' => 'completed', 'occurred_at' => now(),
    ]);
    $activityCount = DB::connection('central')->table('tenant_activity_logs')->where('tenant_id', $tenant->id)->count();
    $databaseName = MySqlTenantIdentifier::databaseNameFor($tenant);
    $productCount = fn (): int => (int) DB::connection('tenant_provisioner')
        ->table($databaseName.'.products')->where('sku', 'LIFECYCLE-KEEP')->count();

    $this->actingAs($admin, 'central')->delete(route('admin.tenants.destroy', $tenant))
        ->assertRedirect(route('admin.tenants.index'));
    expect($tenant->fresh()->status)->toBe('inactive')
        ->and($tenant->fresh()->requested_status)->toBe('inactive')
        ->and($productCount())->toBe(1);

    $this->delete(route('admin.tenants.archive', $tenant))
        ->assertRedirect(route('admin.tenants.index'));
    expect(Tenant::find($tenant->id))->toBeNull()
        ->and(Tenant::withTrashed()->findOrFail($tenant->id)->trashed())->toBeTrue()
        ->and($tenant->domains()->where('domain', 'lifecycle-retained.test')->exists())->toBeTrue()
        ->and(DB::connection('central')->table('tenant_activity_logs')->where('tenant_id', $tenant->id)->count())->toBe($activityCount)
        ->and($productCount())->toBe(1);

    $this->post(route('admin.tenants.restore', $tenant))->assertRedirect(route('admin.tenants.index'));
    expect($tenant->fresh()->status)->toBe('inactive')
        ->and($tenant->fresh()->requested_status)->toBe('inactive')
        ->and(DB::connection('central')->table('tenant_activity_logs')->where('tenant_id', $tenant->id)->count())->toBe($activityCount)
        ->and($productCount())->toBe(1);

    $this->post(route('admin.tenants.activate', $tenant))
        ->assertRedirect(route('admin.tenants.index'))->assertSessionHasNoErrors();
    expect($tenant->fresh()->status)->toBe('active')
        ->and($tenant->fresh()->requested_status)->toBe('active')
        ->and($productCount())->toBe(1);

    $this->post(route('admin.tenants.activate', $tenant))->assertSessionHasErrors('tenant_activation');
});
