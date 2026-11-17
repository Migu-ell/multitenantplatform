<?php

use App\Enums\SubscriptionTier;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\TenantStorageGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function extraStorageOperator(string $role = 'super_admin', bool $active = true): CentralUser
{
    return CentralUser::create([
        'name' => 'Storage Operator', 'email' => Str::uuid().'@example.test',
        'password' => 'password', 'role' => $role, 'is_active' => $active,
    ]);
}

function extraStorageTenant(string $id, ?string $tier = 'starter'): Tenant
{
    return Tenant::create([
        'id' => $id, 'shop_name' => 'Shop '.$id, 'owner_name' => 'Synthetic Owner',
        'email' => $id.'@example.test', 'phone_number' => '09171234567',
        'status' => 'inactive', 'requested_status' => 'inactive', 'subscription_tier' => $tier,
    ]);
}

test('a storage grant adds one gigabyte without changing the tier and retries are idempotent', function (): void {
    $tenant = extraStorageTenant('extra-storage-grant');
    $operator = extraStorageOperator();
    $this->actingAs($operator, 'central');
    $url = route('admin.tenants.storage-grants.store', $tenant);
    $requestId = (string) Str::uuid();

    $this->post($url, ['request_id' => $requestId])->assertRedirect(route('admin.tenants.show', $tenant))->assertSessionHasNoErrors();
    $this->post($url, ['request_id' => $requestId])->assertRedirect(route('admin.tenants.show', $tenant))->assertSessionHasNoErrors();
    expect($tenant->storageGrants()->count())->toBe(1);
    expect($tenant->storageGrants()->firstOrFail()->granted_by)->toBe($operator->getKey());
    expect($tenant->fresh()->subscription_tier)->toBe(SubscriptionTier::Starter);
    $this->get(route('admin.tenants.show', $tenant))->assertOk()
        ->assertSee('Plan storage')->assertSee('Extra storage')->assertSee('Total storage')
        ->assertSee('500 MB')->assertSee('1 GB')->assertSee('1.5 GB');

    $this->post($url, ['request_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
    expect($tenant->storageGrants()->count())->toBe(2);
    $this->get(route('admin.tenants.show', $tenant))->assertOk()->assertSee('2.5 GB');
    expect($tenant->fresh()->subscription_tier)->toBe(SubscriptionTier::Starter);

    $other = extraStorageTenant('extra-storage-other', 'plus');
    $this->post(route('admin.tenants.storage-grants.store', $other), ['request_id' => $requestId])->assertSessionHasNoErrors();
    expect($other->storageGrants()->count())->toBe(1);

    $tenant->forceFill(['subscription_tier' => SubscriptionTier::Plus])->save();
    $this->get(route('admin.tenants.show', $tenant))->assertOk()->assertSee('3 GB');
    $tenant->forceFill(['subscription_tier' => null])->save();
    $this->get(route('admin.tenants.show', $tenant))->assertOk()->assertSee('2.5 GB')
        ->assertSee('Adjust storage');
    expect($tenant->storageGrants()->count())->toBe(2);
});

test('storage grant requests require valid ids and legacy null tiers use starter', function (): void {
    $tenant = extraStorageTenant('extra-storage-validation');
    $unassigned = extraStorageTenant('extra-storage-unassigned', null);
    $this->actingAs(extraStorageOperator(), 'central');
    $this->post(route('admin.tenants.storage-grants.store', $tenant), [])->assertSessionHasErrors('request_id');
    $this->post(route('admin.tenants.storage-grants.store', $tenant), ['request_id' => 'invalid'])->assertSessionHasErrors('request_id');
    $this->post(route('admin.tenants.storage-grants.store', $unassigned), ['request_id' => (string) Str::uuid()])
        ->assertSessionHasNoErrors();
    expect(TenantStorageGrant::query()->count())->toBe(1);
    $this->get(route('admin.tenants.show', $tenant))->assertOk()->assertSee('500 MB');
    expect($unassigned->fresh()->subscription_tier)->toBeNull();
});

test('storage grants require an active central super admin and reject archived tenants', function (): void {
    $tenant = extraStorageTenant('extra-storage-auth');
    $url = route('admin.tenants.storage-grants.store', $tenant);
    $payload = ['request_id' => (string) Str::uuid()];
    $this->post($url, $payload)->assertRedirect(route('admin.login'));
    $staff = extraStorageOperator('cashier');
    $this->actingAs($staff, 'central')->withSession(['password_hash_central' => $staff->password])
        ->post($url, $payload)->assertForbidden();
    $inactive = extraStorageOperator('super_admin', false);
    $this->actingAs($inactive, 'central')->post($url, $payload)->assertRedirect(route('admin.login'));
    $this->actingAs(extraStorageOperator(), 'central');
    $tenant->delete();
    $this->post($url, $payload)->assertNotFound();
    expect(TenantStorageGrant::query()->count())->toBe(0);
});

test('storage warning thresholds use the plan plus granted storage', function (): void {
    $summary = function (int $bytes) {
        return $this->blade('<x-tenant-storage-summary :tier="$tier" :usage="$usage" :extra-gigabytes="1" />', [
            'tier' => SubscriptionTier::Starter,
            'usage' => ['available' => true, 'bytes' => $bytes, 'measured_at' => now()->toImmutable()],
        ]);
    };

    $summary(1_199_999_999)->assertDontSee('approaching its total allowance');
    $summary(1_200_000_000)->assertSee('approaching its total allowance');
    $summary(1_499_999_999)->assertSee('approaching its total allowance')->assertDontSee('reached its total allowance');
    $summary(1_500_000_000)->assertSee('reached its total allowance');
});

test('an operator can correct a total without losing grant history and safely retry', function (): void {
    $tenant = extraStorageTenant('storage-correction', 'plus');
    $operator = extraStorageOperator();
    $this->actingAs($operator, 'central');
    for ($i = 0; $i < 6; $i++) {
        $this->post(route('admin.tenants.storage-grants.store', $tenant), ['request_id' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
    }
    expect($tenant->extraStorageGigabytes())->toBe(6);
    $payload = ['request_id' => (string) Str::uuid(), 'total_gb' => '5',
        'expected_extra_gb' => 6, 'expected_tier' => 'plus'];
    $url = route('admin.tenants.storage-allowance.update', $tenant);
    $this->put($url, $payload)->assertRedirect(route('admin.tenants.show', $tenant))->assertSessionHasNoErrors();
    $this->put($url, $payload)->assertRedirect(route('admin.tenants.show', $tenant))->assertSessionHasNoErrors();
    expect($tenant->fresh()->extraStorageGigabytes())->toBe(4)
        ->and($tenant->storageGrants()->count())->toBe(7);
    $adjustment = $tenant->storageGrants()->where('request_id', $payload['request_id'])->sole();
    expect((int) $adjustment->delta_gigabytes)->toBe(-2)
        ->and($adjustment->granted_by)->toBe($operator->id);
    $this->get(route('admin.tenants.show', $tenant))->assertOk()->assertSee('5 GB');

    $this->put($url, ['request_id' => (string) Str::uuid(), 'total_gb' => '1',
        'expected_extra_gb' => 4, 'expected_tier' => 'plus'])->assertSessionHasNoErrors();
    expect($tenant->fresh()->extraStorageGigabytes())->toBe(0)
        ->and($tenant->storageGrants()->count())->toBe(8);
});

test('stale storage totals and tier changes cannot overwrite a newer adjustment', function (): void {
    $tenant = extraStorageTenant('storage-stale', 'starter');
    $this->actingAs(extraStorageOperator(), 'central');
    $url = route('admin.tenants.storage-allowance.update', $tenant);
    $payload = ['request_id' => (string) Str::uuid(), 'total_gb' => '1.5',
        'expected_extra_gb' => 0, 'expected_tier' => 'starter'];
    $this->put($url, $payload)->assertSessionHasNoErrors();
    $this->put($url, [...$payload, 'request_id' => (string) Str::uuid(), 'total_gb' => '2.5'])
        ->assertSessionHasErrors('storage_allowance');
    $tenant->forceFill(['subscription_tier' => SubscriptionTier::Plus])->save();
    $this->put($url, [...$payload, 'request_id' => (string) Str::uuid(), 'expected_extra_gb' => 1])
        ->assertSessionHasErrors('storage_allowance');
    expect($tenant->fresh()->extraStorageGigabytes())->toBe(1)
        ->and($tenant->storageGrants()->count())->toBe(1);
});

test('storage adjustments validate their target and require an active super admin', function (): void {
    $tenant = extraStorageTenant('storage-adjustment-validation', 'starter');
    $url = route('admin.tenants.storage-allowance.update', $tenant);
    $payload = ['request_id' => (string) Str::uuid(), 'total_gb' => '1.5',
        'expected_extra_gb' => 0, 'expected_tier' => 'starter'];
    $this->put($url, $payload)->assertRedirect(route('admin.login'));
    $staff = extraStorageOperator('cashier');
    $this->actingAs($staff, 'central')->withSession(['password_hash_central' => $staff->password])
        ->put($url, $payload)->assertForbidden();
    $inactive = extraStorageOperator('super_admin', false);
    $this->actingAs($inactive, 'central')->put($url, $payload)->assertRedirect(route('admin.login'));
    $this->actingAs(extraStorageOperator(), 'central');
    foreach (['-1', '0', '1', '1.25'] as $invalid) {
        $this->put($url, [...$payload, 'request_id' => (string) Str::uuid(), 'total_gb' => $invalid])
            ->assertSessionHasErrors('total_gb');
    }
    $this->put($url, [...$payload, 'request_id' => 'invalid'])->assertSessionHasErrors('request_id');
    $this->put($url, collect($payload)->except('expected_tier')->all())->assertSessionHasErrors('expected_tier');
    expect($tenant->fresh()->extraStorageGigabytes())->toBe(0)
        ->and($tenant->storageGrants()->count())->toBe(0);
    $tenant->delete();
    $this->put($url, $payload)->assertNotFound();
});

test('a legacy null tier uses starter for storage adjustments', function (): void {
    $tenant = extraStorageTenant('storage-unassigned-reduction', 'plus');
    $this->actingAs(extraStorageOperator(), 'central');
    $this->post(route('admin.tenants.storage-grants.store', $tenant), ['request_id' => (string) Str::uuid()])
        ->assertSessionHasNoErrors();
    $tenant->forceFill(['subscription_tier' => null])->save();
    $url = route('admin.tenants.storage-allowance.update', $tenant);
    $this->put($url, ['request_id' => (string) Str::uuid(), 'total_gb' => '0.5',
        'expected_extra_gb' => 1, 'expected_tier' => 'starter'])->assertSessionHasNoErrors();
    expect($tenant->fresh()->extraStorageGigabytes())->toBe(0);
});
