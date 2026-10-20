<?php

use App\Models\CentralUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function passwordAdmin(): CentralUser
{
    $admin = CentralUser::create([
        'name' => 'Password Admin', 'email' => 'password-admin@example.test',
        'password' => 'CurrentPassword123!', 'role' => 'super_admin', 'is_active' => true,
    ]);

    $admin->forceFill(['remember_token' => 'previous-remember-token'])->save();

    return $admin;
}

test('super admins change only their own password and must sign in again', function (): void {
    $admin = passwordAdmin();
    $other = CentralUser::create([
        'name' => 'Other Admin', 'email' => 'other-password-admin@example.test',
        'password' => 'OtherPassword123!', 'role' => 'super_admin', 'is_active' => true,
    ]);
    $this->actingAs($admin, 'central')->get(route('admin.settings.index'))->assertOk()
        ->assertSee('Account security')->assertSee(route('admin.settings.password.edit'), false);
    $this->get(route('admin.settings.password.edit'))->assertOk()
        ->assertSee('Current password')->assertSee('Confirm new password');
    $this->put(route('admin.settings.password.update'), [
        'current_password' => 'CurrentPassword123!', 'password' => 'NewPassword123!',
        'password_confirmation' => 'NewPassword123!', 'user_id' => $other->id,
    ])->assertRedirect(route('admin.login'))->assertSessionHas('status');
    $this->assertGuest('central');
    expect(Hash::check('NewPassword123!', $admin->fresh()->password))->toBeTrue()
        ->and($admin->fresh()->remember_token)->not->toBe('previous-remember-token')
        ->and(Hash::check('OtherPassword123!', $other->fresh()->password))->toBeTrue();

    $this->post(route('admin.login'), ['email' => $admin->email, 'password' => 'CurrentPassword123!'])
        ->assertSessionHasErrors('email');
    $this->post(route('admin.login'), ['email' => $admin->email, 'password' => 'NewPassword123!'])
        ->assertRedirect(route('admin.dashboard'));
});

test('incorrect current passwords weak passwords and mismatched confirmation cannot change the admin password', function (): void {
    $admin = passwordAdmin();
    $this->actingAs($admin, 'central')->from(route('admin.settings.password.edit'))->put(route('admin.settings.password.update'), [
        'current_password' => 'incorrect-password', 'password' => 'NewPassword123!', 'password_confirmation' => 'NewPassword123!',
    ])->assertSessionHasErrors('current_password')->assertSessionMissing('_old_input.current_password');
    $this->put(route('admin.settings.password.update'), [
        'current_password' => 'CurrentPassword123!', 'password' => 'short', 'password_confirmation' => 'different',
    ])->assertSessionHasErrors('password');
    expect(Hash::check('CurrentPassword123!', $admin->fresh()->password))->toBeTrue();
    $this->assertAuthenticatedAs($admin, 'central');
});

test('the admin password endpoint rejects guests and other roles and expires stale authenticated sessions', function (): void {
    $this->put(route('admin.settings.password.update'))->assertRedirect(route('admin.login'));
    $staff = CentralUser::create([
        'name' => 'Cashier', 'email' => 'cashier-password@example.test', 'password' => 'password',
        'role' => 'cashier', 'is_active' => true,
    ]);
    $this->actingAs($staff, 'central')->put(route('admin.settings.password.update'))->assertForbidden();
    $admin = passwordAdmin();
    $oldHash = $admin->password;
    $admin->forceFill(['password' => 'ChangedElsewhere123!'])->save();
    $this->actingAs($admin->fresh(), 'central')->withSession(['password_hash_central' => $oldHash])
        ->get(route('admin.settings.index'))->assertRedirect(route('admin.login'));
    $this->assertGuest('central');
});
