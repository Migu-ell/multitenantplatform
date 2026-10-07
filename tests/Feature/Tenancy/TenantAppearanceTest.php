<?php

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;

test('shop appearance is saved per tenant and applies to staff', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('appearance_'.$suffix, 'appearance-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;

    initializeTestTenant($tenant);
    $cashier = User::create([
        'name' => 'Cashier',
        'email' => 'cashier@'.$tenant->domains->first()->domain,
        'password' => 'password',
        'role' => 'cashier',
        'is_active' => true,
    ]);
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/settings')
        ->assertOk()
        ->assertSee('name="theme" value="classic"', false)
        ->assertSee('data-tenant-theme="classic"', false);

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->put($baseUrl.'/settings/appearance', ['theme' => 'evergreen'])
        ->assertRedirect($baseUrl.'/settings');

    expect(Tenant::query()->findOrFail($tenant->id)->ui_theme)->toBe('evergreen');

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/dashboard')
        ->assertOk()
        ->assertSee('data-tenant-theme="evergreen"', false);

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->put($baseUrl.'/settings/appearance', ['theme' => 'graphite'])
        ->assertForbidden();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->put($baseUrl.'/settings/appearance', ['theme' => 'untrusted'])
        ->assertSessionHasErrors('theme');

    expect(Tenant::query()->findOrFail($tenant->id)->ui_theme)->toBe('evergreen');
});

test('a second tenant keeps the default appearance', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$first, $firstAdmin] = provisionTestTenant('appearance_a_'.$suffix, 'appearance-a-'.$suffix.'.test');
    [$second, $secondAdmin] = provisionTestTenant('appearance_b_'.$suffix, 'appearance-b-'.$suffix.'.test');

    $this->actingAs($firstAdmin, 'web')->withSession(['tenant_context_id' => $first->id])
        ->put('http://'.$first->domains->first()->domain.'/settings/appearance', ['theme' => 'graphite'])
        ->assertRedirect();

    $this->actingAs($secondAdmin, 'web')->withSession(['tenant_context_id' => $second->id])
        ->get('http://'.$second->domains->first()->domain.'/dashboard')
        ->assertOk()
        ->assertSee('data-tenant-theme="classic"', false);

    expect(Tenant::query()->findOrFail($second->id)->ui_theme)->toBeNull();
});
