<?php

use App\Enums\SubscriptionTier;
use App\Models\CentralUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function subscriptionOperator(string $role = 'super_admin'): CentralUser
{
    return CentralUser::create([
        'name' => 'Subscription Operator', 'email' => 'subscription-'.$role.'@example.test',
        'password' => 'password', 'role' => $role, 'is_active' => true,
    ]);
}

function subscriptionTenant(string $id, ?string $tier = null): Tenant
{
    return Tenant::create([
        'id' => $id, 'shop_name' => 'Shop '.$id, 'owner_name' => 'Owner '.$id,
        'email' => $id.'@example.test', 'phone_number' => '09171234567',
        'status' => 'inactive', 'requested_status' => 'inactive', 'subscription_tier' => $tier,
    ]);
}

function subscriptionUpdatePayload(Tenant $tenant): array
{
    return [
        'shop_name' => $tenant->shop_name, 'owner_name' => $tenant->owner_name,
        'phone_number' => '09171234567', 'status' => 'inactive',
    ];
}

test('a super admin can assign a tier when creating a tenant', function (): void {
    Queue::fake();
    $this->actingAs(subscriptionOperator(), 'central');
    $form = $this->get(route('admin.tenants.create'))->assertOk()
        ->assertSee('Starter')->assertSee('Plus')->assertSee('Pro')
        ->assertSee('500 MB')->assertSee('1 GB')->assertSee('2 GB')->assertDontSee('Unassigned');
    $document = new DOMDocument;
    @$document->loadHTML($form->getContent());
    $options = (new DOMXPath($document))->query('//select[@name="subscription_tier"]/option');
    expect($options->length)->toBe(3)
        ->and(array_map(fn ($option) => $option->getAttribute('value'), iterator_to_array($options)))
        ->toBe(['starter', 'plus', 'pro']);

    $payload = [
        'shop_name' => 'Subscription Store', 'business_address' => 'Manila',
        'owner_name' => 'Synthetic Owner', 'email' => 'subscription-store@example.test',
        'phone_number' => '09171234567', 'password' => 'temporary-password',
        'status' => 'inactive', 'subscription_tier' => 'plus',
    ];
    $this->post(route('admin.tenants.store'), collect($payload)->except('subscription_tier')->all())
        ->assertSessionHasErrors('subscription_tier');
    $this->post(route('admin.tenants.store'), [...$payload, 'subscription_tier' => null])
        ->assertSessionHasErrors('subscription_tier');
    $this->post(route('admin.tenants.store'), [...$payload, 'subscription_tier' => 'enterprise'])
        ->assertSessionHasErrors('subscription_tier');
    expect(Tenant::where('email', $payload['email'])->exists())->toBeFalse();
    $this->post(route('admin.tenants.store'), $payload)->assertRedirect(route('admin.tenants.index'))->assertSessionHasNoErrors();
    $tenant = Tenant::where('email', $payload['email'])->firstOrFail();
    expect($tenant->subscription_tier)->toBe(SubscriptionTier::Plus);
    $this->get(route('admin.tenants.show', $tenant))->assertOk()->assertSee('Plus')->assertSee('1 GB');
});

test('tier updates validate supplied values and preserve an omitted tier', function (): void {
    $tenant = subscriptionTenant('subscription-update', 'starter');
    $this->actingAs(subscriptionOperator(), 'central');
    $payload = subscriptionUpdatePayload($tenant);

    $this->put(route('admin.tenants.update', $tenant), [...$payload, 'subscription_tier' => 'pro'])
        ->assertRedirect(route('admin.tenants.index'))->assertSessionHasNoErrors();
    expect($tenant->fresh()->subscription_tier)->toBe(SubscriptionTier::Pro);
    $this->put(route('admin.tenants.update', $tenant), $payload)->assertSessionHasNoErrors();
    expect($tenant->fresh()->subscription_tier)->toBe(SubscriptionTier::Pro);
    $this->from(route('admin.tenants.edit', $tenant))->put(route('admin.tenants.update', $tenant), [...$payload, 'subscription_tier' => 'enterprise'])
        ->assertSessionHasErrors('subscription_tier');
    expect($tenant->fresh()->subscription_tier)->toBe(SubscriptionTier::Pro);
    $this->put(route('admin.tenants.update', $tenant), [...$payload, 'subscription_tier' => null])->assertSessionHasErrors('subscription_tier');
    expect($tenant->fresh()->subscription_tier)->toBe(SubscriptionTier::Pro);
});

test('the tenant list distinguishes assigned tiers', function (): void {
    subscriptionTenant('tier-starter', 'starter');
    subscriptionTenant('tier-plus', 'plus');
    subscriptionTenant('tier-pro', 'pro');
    $response = $this->actingAs(subscriptionOperator(), 'central')->get(route('admin.tenants.index'))->assertOk();
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    $tierColumn = $xpath->evaluate('count(//th[normalize-space(.)="Tier"]/preceding-sibling::th)') + 1;
    foreach (['tier-starter' => 'Starter', 'tier-plus' => 'Plus', 'tier-pro' => 'Pro'] as $id => $label) {
        expect($xpath->evaluate('normalize-space(//tr[contains(., "Shop '.$id.'")]/td['.$tierColumn.'])'))->toBe($label);
    }
});

test('the starter backfill preserves assigned tiers and storage grants', function (): void {
    $legacy = subscriptionTenant('tier-backfill-null');
    $plus = subscriptionTenant('tier-backfill-plus', 'plus');
    $pro = subscriptionTenant('tier-backfill-pro', 'pro');
    $legacy->storageGrants()->create(['request_id' => (string) Str::uuid(), 'delta_gigabytes' => 1]);

    $migration = require database_path('migrations/2026_11_17_141115_assign_starter_to_tenants_without_subscription_tier.php');
    $migration->up();

    expect($legacy->fresh()->subscription_tier)->toBe(SubscriptionTier::Starter)
        ->and($plus->fresh()->subscription_tier)->toBe(SubscriptionTier::Plus)
        ->and($pro->fresh()->subscription_tier)->toBe(SubscriptionTier::Pro)
        ->and($legacy->fresh()->extraStorageGigabytes())->toBe(1);
});

test('tier changes require central super admin authorization', function (): void {
    $tenant = subscriptionTenant('subscription-auth', 'starter');
    $payload = [...subscriptionUpdatePayload($tenant), 'subscription_tier' => 'pro'];
    $this->put(route('admin.tenants.update', $tenant), $payload)->assertRedirect(route('admin.login'));
    $staff = subscriptionOperator('cashier');
    $this->actingAs($staff, 'central')->withSession(['password_hash_central' => $staff->password])
        ->put(route('admin.tenants.update', $tenant), $payload)->assertForbidden();
    expect($tenant->fresh()->subscription_tier)->toBe(SubscriptionTier::Starter);
});

test('the same measured database size warns only at the assigned tier thresholds', function (): void {
    $warnings = function (SubscriptionTier $tier, int $bytes) {
        return $this->blade('<x-tenant-storage-summary :tier="$tier" :usage="$usage" />', [
            'tier' => $tier,
            'usage' => ['available' => true, 'bytes' => $bytes, 'measured_at' => now()->toImmutable()],
        ]);
    };

    $warnings(SubscriptionTier::Starter, 399_000_000)->assertDontSee('approaching its total allowance');
    $warnings(SubscriptionTier::Starter, 400_000_000)->assertSee('approaching its total allowance');
    $warnings(SubscriptionTier::Starter, 500_000_000)->assertSee('reached its total allowance');
    $warnings(SubscriptionTier::Plus, 500_000_000)->assertDontSee('reached its total allowance')->assertDontSee('approaching its total allowance');
});
