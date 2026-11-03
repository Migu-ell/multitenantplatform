<?php

use App\Models\User;
use App\Notifications\TenantPasswordCodeNotification;
use App\Support\Auth\TenantSessionFingerprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

function staffPasswordFixture(string $suffix, string $role = 'cashier'): array
{
    $domain = 'staff-pass-'.str_replace('_', '-', $suffix).'.test';
    [$tenant, $admin] = provisionTestTenant('staff_pass_'.$suffix, $domain);
    initializeTestTenant($tenant);
    $staff = User::query()->create([
        'name' => 'Synthetic '.ucfirst($role),
        'username' => 'cashier_'.$suffix,
        'email' => null,
        'password' => 'Old synthetic password 123!',
        'role' => $role,
        'is_active' => true,
    ]);
    tenancy()->end();

    return [$tenant, $admin, $staff, 'http://'.$domain];
}

test('new staff must choose a password before using workspace routes', function (): void {
    [$tenant, $admin, , $base] = staffPasswordFixture('create');

    $this->post($base.'/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
    $this->post($base.'/staff', [
        'name' => 'New Synthetic Cashier',
        'username' => 'new_cashier_create',
        'email' => null,
        'role' => 'cashier',
        'password' => 'Assigned synthetic password 123!',
        'password_confirmation' => 'Assigned synthetic password 123!',
    ])->assertRedirect($base.'/staff');

    initializeTestTenant($tenant);
    $staff = User::query()->where('username', 'new_cashier_create')->firstOrFail();
    expect($staff->password_change_required)->toBeTrue();
    tenancy()->end();

    $this->post($base.'/logout')->assertRedirect();
    $this->post($base.'/login', ['email' => 'new_cashier_create', 'password' => 'Assigned synthetic password 123!'])->assertRedirect();
    $this->get($base.'/dashboard')->assertRedirect($base.'/staff-password/change');
    $this->get($base.'/settings')->assertRedirect($base.'/staff-password/change');
    $this->get($base.'/profile')->assertRedirect($base.'/staff-password/change');
    $this->getJson($base.'/dashboard')->assertStatus(423)->assertJsonPath('change_url', $base.'/staff-password/change');
    $this->get($base.'/staff-password/change')->assertOk()
        ->assertSee('data-offline-logout', false)->assertSee('magjp-offline-owner-key', false);
});

test('staff creation requires a matching password of at least twelve characters', function (): void {
    [$tenant, $admin, , $base] = staffPasswordFixture('validation');
    $this->post($base.'/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
    $payload = ['name' => 'Synthetic Staff', 'username' => 'validation_staff', 'role' => 'cashier'];

    $this->post($base.'/staff', $payload + ['password' => 'short', 'password_confirmation' => 'short'])
        ->assertSessionHasErrors('password');
    $this->post($base.'/staff', $payload + ['password' => 'long enough password'])
        ->assertSessionHasErrors('password_confirmation');
    $this->post($base.'/staff', $payload + ['password' => 'long enough password', 'password_confirmation' => 'different password'])
        ->assertSessionHasErrors('password');

    initializeTestTenant($tenant);
    expect(User::query()->where('username', 'validation_staff')->exists())->toBeFalse();
    tenancy()->end();

    $this->post($base.'/staff', $payload + ['password' => 'abcdefghijkl', 'password_confirmation' => 'abcdefghijkl'])
        ->assertRedirect($base.'/staff')->assertSessionHasNoErrors();
    initializeTestTenant($tenant);
    $created = User::query()->where('username', 'validation_staff')->firstOrFail();
    expect(Hash::check('abcdefghijkl', $created->password))->toBeTrue()
        ->and($created->password_change_required)->toBeTrue();
    tenancy()->end();
});

test('staff password change checks current password, sends no code, clears the flag and requires sign in', function (string $role): void {
    Notification::fake();
    [$tenant, , $staff, $base] = staffPasswordFixture('self_'.$role, $role);
    $oldFingerprint = TenantSessionFingerprint::for($staff);
    initializeTestTenant($tenant);
    $staff->forceFill(['password_change_required' => true])->save();
    tenancy()->end();

    $this->post($base.'/login', ['email' => $staff->username, 'password' => 'Old synthetic password 123!'])->assertRedirect();
    $new = 'New synthetic password 456!';
    $this->from($base.'/staff-password/change')->put($base.'/staff-password', [
        'current_password' => 'incorrect synthetic password',
        'password' => $new,
        'password_confirmation' => $new,
    ])->assertSessionHasErrors('current_password');
    $this->from($base.'/staff-password/change')->put($base.'/staff-password', [
        'current_password' => 'Old synthetic password 123!',
        'password' => 'Old synthetic password 123!',
        'password_confirmation' => 'Old synthetic password 123!',
    ])->assertSessionHasErrors('password');
    $this->put($base.'/staff-password', [
        'current_password' => 'Old synthetic password 123!',
        'password' => $new,
        'password_confirmation' => $new,
    ])->assertRedirect($base.'/login');

    initializeTestTenant($tenant);
    $fresh = $staff->fresh();
    expect($fresh->password_change_required)->toBeFalse()
        ->and(Hash::check($new, $fresh->password))->toBeTrue();
    $activity = DB::connection('central')->table('tenant_activity_logs')
        ->where('tenant_id', $tenant->id)->where('route_name', 'staff.password.update')->where('outcome', 'completed')->sole();
    expect($activity->actor_id)->toBe($staff->id)
        ->and($activity->details)->not->toContain($new, 'Old synthetic password 123!');
    tenancy()->end();
    Notification::assertNothingSent();
    $this->get($base.'/dashboard')->assertRedirect($base.'/login');
    $this->post($base.'/login', ['email' => $staff->username, 'password' => 'Old synthetic password 123!'])
        ->assertSessionHasErrors('email');
    $this->post($base.'/login', ['email' => $staff->username, 'password' => $new])->assertRedirect();
    $this->get($base.'/dashboard')->assertOk();
    $this->withSession([TenantSessionFingerprint::SESSION_KEY => $oldFingerprint])
        ->getJson($base.'/dashboard')->assertUnauthorized();
})->with(['cashier', 'technician']);

test('only shop admin code can reset staff password and reset forces a personal change', function (): void {
    Notification::fake();
    [$tenant, $admin, $staff, $base] = staffPasswordFixture('reset');
    $this->post($base.'/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
    $this->post($base.'/staff/'.$staff->id.'/password/code')->assertRedirect();
    Notification::assertSentTo($admin, TenantPasswordCodeNotification::class);
    Notification::assertNotSentTo($staff, TenantPasswordCodeNotification::class);
    $challenge = session('staff_password_challenge_'.$staff->id);
    $notification = Notification::sent($admin, TenantPasswordCodeNotification::class)->sole();
    $lines = implode(' ', $notification->toMail($admin)->introLines);
    preg_match('/six-digit code is: ([0-9]{6})/', $lines, $matches);
    $new = 'Admin assigned synthetic password 456!';

    $this->from($base.'/staff/'.$staff->id.'/password')->post($base.'/staff/'.$staff->id.'/password', [
        'challenge_id' => $challenge,
        'code' => $matches[1] === '000000' ? '000001' : '000000',
        'password' => $new,
        'password_confirmation' => $new,
    ])->assertSessionHasErrors('code');
    initializeTestTenant($tenant);
    expect($staff->fresh()->password_change_required)->toBeFalse()
        ->and(Hash::check($new, $staff->fresh()->password))->toBeFalse();
    tenancy()->end();

    $this->post($base.'/staff/'.$staff->id.'/password', [
        'challenge_id' => $challenge,
        'code' => $matches[1],
        'password' => $new,
        'password_confirmation' => $new,
    ])->assertRedirect($base.'/staff');
    initializeTestTenant($tenant);
    $fresh = $staff->fresh();
    expect($fresh->password_change_required)->toBeTrue()
        ->and(Hash::check($new, $fresh->password))->toBeTrue();
});

test('shop admin and inactive staff cannot use the staff self-change endpoint', function (): void {
    [$tenant, $admin, $staff, $base] = staffPasswordFixture('roles');
    $this->post($base.'/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
    $this->get($base.'/staff-password/change')->assertForbidden();
    $this->put($base.'/staff-password', [
        'current_password' => 'password',
        'password' => 'New synthetic password 456!',
        'password_confirmation' => 'New synthetic password 456!',
    ])->assertForbidden();
    $this->post($base.'/logout')->assertRedirect();

    initializeTestTenant($tenant);
    $staff->update(['is_active' => false]);
    tenancy()->end();
    $this->post($base.'/login', ['email' => $staff->username, 'password' => 'Old synthetic password 123!'])
        ->assertSessionHasErrors('email');
});
