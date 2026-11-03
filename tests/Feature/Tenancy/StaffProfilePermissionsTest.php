<?php

use App\Models\Sale;
use App\Models\User;

test('staff with no email can view their profile but cannot submit identity changes', function (string $role): void {
    [$tenant] = provisionTestTenant('profile_staff_'.$role, 'profile-staff-'.$role.'.test');
    initializeTestTenant($tenant);
    $staff = User::query()->create([
        'name' => 'Original staff name',
        'username' => 'profile_'.$role,
        'email' => null,
        'password' => 'password',
        'role' => $role,
        'is_active' => true,
    ]);
    tenancy()->end();

    $base = 'http://profile-staff-'.$role.'.test/profile';
    $settings = 'http://profile-staff-'.$role.'.test/settings';
    $this->actingAs($staff, 'web')->withSession(['tenant_context_id' => $tenant->getTenantKey()]);
    $this->get($base)->assertRedirect($settings);
    $this->get($settings)->assertOk()
        ->assertSee($staff->username)
        ->assertDontSee('name="email"', false)
        ->assertSee('name="current_password"', false)
        ->assertSee('name="password_confirmation"', false)
        ->assertSee('Save new password')
        ->assertDontSee('Your shop administrator manages these details.');

    $passwordHash = $staff->password;
    $this->from($settings)->put('http://profile-staff-'.$role.'.test/staff-password', [
        'current_password' => 'incorrect-current-password',
        'password' => 'New synthetic password 123!',
        'password_confirmation' => 'New synthetic password 123!',
    ])->assertRedirect($settings)->assertSessionHasErrors('current_password');

    $this->patch($base, [
        'name' => 'Forged staff name',
        'username' => 'forged_username',
        'email' => 'forged@example.test',
        'role' => 'shop_admin',
        'is_active' => false,
    ])->assertForbidden();

    initializeTestTenant($tenant);
    expect($staff->fresh()->name)->toBe('Original staff name')
        ->and($staff->fresh()->username)->toBe('profile_'.$role)
        ->and($staff->fresh()->email)->toBeNull()
        ->and($staff->fresh()->role)->toBe($role)
        ->and($staff->fresh()->is_active)->toBeTrue()
        ->and($staff->fresh()->password)->toBe($passwordHash);
})->with(['cashier', 'technician']);

test('staff self deletion is denied and preserves sale attribution and session', function (): void {
    [$tenant] = provisionTestTenant('profile_staff_sale', 'profile-staff-sale.test');
    initializeTestTenant($tenant);
    $cashier = User::query()->create([
        'name' => 'Sale cashier', 'username' => 'sale_cashier', 'email' => null,
        'password' => 'password', 'role' => 'cashier', 'is_active' => true,
    ]);
    $sale = Sale::query()->create([
        'cashier_id' => $cashier->id,
        'subtotal' => '5.00', 'discount_amount' => '0.00',
        'labor_amount' => '0.00', 'vat_amount' => '0.00',
        'total_amount' => '5.00', 'amount_paid' => '5.00',
        'change_amount' => '0.00', 'payment_method' => 'cash',
    ]);
    tenancy()->end();

    $this->actingAs($cashier, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->delete('http://profile-staff-sale.test/profile', ['password' => 'password'])
        ->assertForbidden();

    $this->assertAuthenticatedAs($cashier, 'web');
    initializeTestTenant($tenant);
    expect($cashier->fresh())->not->toBeNull()
        ->and($sale->fresh())->not->toBeNull()
        ->and($sale->fresh()->cashier_id)->toBe($cashier->id);
});
