<?php

use App\Enums\SubscriptionTier;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;

test('subscription settings show only the current shop allowance to its administrator', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$first, $firstAdmin] = provisionTestTenant('tier_a_'.$suffix, 'tier-a-'.$suffix.'.test');
    [$second, $secondAdmin] = provisionTestTenant('tier_b_'.$suffix, 'tier-b-'.$suffix.'.test');
    $first->forceFill(['subscription_tier' => SubscriptionTier::Starter])->save();
    $second->forceFill(['subscription_tier' => SubscriptionTier::Pro])->save();
    $operator = CentralUser::create([
        'name' => 'Storage Operator', 'email' => 'storage-'.$suffix.'@example.test',
        'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
    ]);
    $this->actingAs($operator, 'central')
        ->post(route('admin.tenants.storage-grants.store', $first), ['request_id' => (string) Str::uuid()])
        ->assertSessionHasNoErrors();
    auth()->guard('central')->logout();

    initializeTestTenant($first);
    $cashier = User::create([
        'name' => 'Synthetic Cashier', 'email' => 'cashier@tier-a-'.$suffix.'.test',
        'password' => 'password', 'role' => 'cashier', 'is_active' => true,
    ]);
    tenancy()->end();
    $firstUrl = 'http://'.$first->domains->first()->domain;
    $secondUrl = 'http://'.$second->domains->first()->domain;

    $this->actingAs($firstAdmin, 'web')->withSession(['tenant_context_id' => $first->id])
        ->get($firstUrl.'/settings')->assertOk()->assertSee('Starter')->assertSee('500 MB')->assertSee('1.5 GB')
        ->assertSee('Plan storage')->assertSee('Extra storage')->assertSee('Total storage')
        ->assertDontSee($second->shop_name)->assertDontSee('2 GB');
    $this->actingAs($operator, 'central')
        ->put(route('admin.tenants.storage-allowance.update', $first), [
            'request_id' => (string) Str::uuid(), 'total_gb' => '0.5',
            'expected_extra_gb' => 1, 'expected_tier' => 'starter',
        ])->assertSessionHasNoErrors();
    auth()->guard('central')->logout();
    $this->actingAs($firstAdmin, 'web')->withSession(['tenant_context_id' => $first->id])
        ->get($firstUrl.'/settings')->assertOk()->assertSee('500 MB')->assertDontSee('1.5 GB');
    $this->actingAs($secondAdmin, 'web')->withSession(['tenant_context_id' => $second->id])
        ->get($secondUrl.'/settings')->assertOk()->assertSee('Pro')->assertSee('2 GB')
        ->assertDontSee($first->shop_name)->assertDontSee('500 MB');
    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $first->id])
        ->get($firstUrl.'/settings')->assertOk()->assertDontSee('500 MB')->assertDontSee('Starter');
    $this->actingAs($firstAdmin, 'web')->withSession(['tenant_context_id' => $first->id])
        ->put(route('admin.tenants.update', $second), ['subscription_tier' => 'plus'])
        ->assertRedirect(route('admin.login'));
    expect(Tenant::findOrFail($second->id)->subscription_tier)->toBe(SubscriptionTier::Pro);
});
