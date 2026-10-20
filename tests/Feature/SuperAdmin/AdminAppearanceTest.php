<?php

use App\Models\CentralUser;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('super admin themes use the tenant presets and remain personal to each administrator', function (): void {
    $first = CentralUser::create(['name' => 'First Admin', 'email' => 'first-theme@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
    $second = CentralUser::create(['name' => 'Second Admin', 'email' => 'second-theme@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
    $this->actingAs($first, 'central')->get(route('admin.settings.index'))->assertOk()
        ->assertSee('Classic')->assertSee('Evergreen')->assertSee('Graphite');
    $this->put(route('admin.settings.appearance.update'), ['theme' => 'graphite'])
        ->assertRedirect(route('admin.settings.index'));
    expect($first->fresh()->ui_theme)->toBe('graphite')
        ->and($second->fresh()->ui_theme)->toBeNull();
    $this->get(route('admin.reports.index'))->assertOk()->assertSee('data-tenant-theme="graphite"', false);
    $this->put(route('admin.settings.appearance.update'), ['theme' => 'invalid'])->assertSessionHasErrors('theme');
    expect($first->fresh()->ui_theme)->toBe('graphite');
    $this->actingAs($second, 'central')->withSession(['password_hash_central' => $second->password])->get(route('admin.settings.index'))->assertOk()
        ->assertSee('data-tenant-theme="classic"', false);
});

test('only central super admins can change their own appearance', function (): void {
    $admin = CentralUser::create(['name' => 'Theme Admin', 'email' => 'theme-admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
    $staff = CentralUser::create(['name' => 'Central Staff', 'email' => 'central-staff@example.test', 'password' => 'password', 'role' => 'cashier', 'is_active' => true]);

    $this->put(route('admin.settings.appearance.update'), ['theme' => 'graphite'])
        ->assertRedirect(route('admin.login'));
    $this->actingAs($staff, 'central')->put(route('admin.settings.appearance.update'), ['theme' => 'graphite'])
        ->assertForbidden();
    expect($admin->fresh()->ui_theme)->toBeNull()
        ->and($staff->fresh()->ui_theme)->toBeNull();
});
