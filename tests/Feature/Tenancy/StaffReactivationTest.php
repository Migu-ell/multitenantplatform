<?php

use App\Models\User;
use Illuminate\Support\Str;

test('shop admin can reactivate staff while staff and other roles cannot', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$tenant, $admin] = provisionTestTenant('reactivate_'.$suffix, 'reactivate-'.$suffix.'.test');
    $baseUrl = 'http://'.$tenant->domains->first()->domain;

    initializeTestTenant($tenant);
    $cashier = User::create([
        'name' => 'Inactive cashier', 'username' => 'inactive.cashier',
        'password' => 'synthetic-password-123', 'role' => 'cashier', 'is_active' => false,
    ]);
    $technician = User::create([
        'name' => 'Active technician', 'username' => 'active.technician',
        'password' => 'synthetic-password-123', 'role' => 'technician', 'is_active' => true,
    ]);
    tenancy()->end();

    $this->actingAs($technician, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->patch($baseUrl.'/staff/'.$cashier->id.'/activate')->assertForbidden();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->patch($baseUrl.'/staff/'.$admin->id.'/activate')->assertNotFound();
    $this->patch($baseUrl.'/staff/'.$cashier->id.'/activate')
        ->assertRedirect($baseUrl.'/staff')
        ->assertSessionHas('success');

    initializeTestTenant($tenant);
    expect(User::findOrFail($cashier->id)->is_active)->toBeTrue();
    tenancy()->end();
});

test('staff reactivation stays within the current tenant database', function (): void {
    $suffix = Str::lower(Str::random(6));
    [$firstTenant, $firstAdmin] = provisionTestTenant('reactivate_a_'.$suffix, 'reactivate-a-'.$suffix.'.test');
    [$secondTenant] = provisionTestTenant('reactivate_b_'.$suffix, 'reactivate-b-'.$suffix.'.test');

    initializeTestTenant($secondTenant);
    $otherStaff = User::create([
        'name' => 'Other tenant cashier', 'username' => 'other.cashier',
        'password' => 'synthetic-password-123', 'role' => 'cashier', 'is_active' => false,
    ]);
    tenancy()->end();

    $this->actingAs($firstAdmin, 'web')->withSession(['tenant_context_id' => $firstTenant->id])
        ->patch('http://'.$firstTenant->domains->first()->domain.'/staff/'.$otherStaff->id.'/activate')
        ->assertNotFound();

    initializeTestTenant($secondTenant);
    expect(User::findOrFail($otherStaff->id)->is_active)->toBeFalse();
    tenancy()->end();
});
