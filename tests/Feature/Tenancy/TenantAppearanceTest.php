<?php

use App\Models\Quotation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;

test('shop appearance is saved per tenant and applies to staff', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('appearance_'.$suffix, 'appearance-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;

    initializeTestTenant($tenant);
    $tenant->setAttribute('quotation_platform_credit', false);
    $tenant->save();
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
        ->assertViewHas('selectedTheme', 'classic')
        ->assertSee('name="theme" value="classic"', false)
        ->assertDontSee('Prepared with MTP')
        ->assertDontSee('quotation_platform_credit')
        ->assertSee('data-tenant-theme="classic"', false);

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->put($baseUrl.'/settings/appearance', ['theme' => 'evergreen', 'quotation_platform_credit' => true])
        ->assertRedirect($baseUrl.'/settings');

    expect(Tenant::query()->findOrFail($tenant->id)->ui_theme)->toBe('evergreen');
    expect(Tenant::query()->findOrFail($tenant->id)->quotation_platform_credit)->toBeFalse();

    $tenant = $tenant->fresh();
    $tenant->setAttribute('quotation_platform_credit', true);
    $tenant->save();
    initializeTestTenant($tenant);
    $quotation = Quotation::query()->create([
        'created_by' => $admin->id,
        'quote_no' => 'APPEARANCE-'.$suffix,
        'customer_name' => 'Synthetic customer',
        'total_amount' => '10.00',
        'status' => 'draft',
    ]);
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/quotations/'.$quotation->id.'/print')
        ->assertOk()
        ->assertDontSee('Prepared with MTP');

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($baseUrl.'/dashboard')
        ->assertOk()
        ->assertSee('data-tenant-theme="evergreen"', false);

    $this->actingAs($cashier, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->put($baseUrl.'/settings/appearance', ['theme' => 'graphite', 'quotation_platform_credit' => false])
        ->assertForbidden();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->put($baseUrl.'/settings/appearance', ['theme' => 'untrusted'])
        ->assertSessionHasErrors('theme');

    expect(Tenant::query()->findOrFail($tenant->id)->ui_theme)->toBe('evergreen');
    expect(Tenant::query()->findOrFail($tenant->id)->quotation_platform_credit)->toBeTrue();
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
    $this->actingAs($secondAdmin, 'web')->withSession(['tenant_context_id' => $second->id])
        ->get('http://'.$second->domains->first()->domain.'/settings')
        ->assertOk()
        ->assertDontSee('Prepared with MTP')
        ->assertDontSee('quotation_platform_credit');
});
