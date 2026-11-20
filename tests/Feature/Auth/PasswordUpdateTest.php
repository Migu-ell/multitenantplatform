<?php

use App\Models\User;
use App\Notifications\TenantPasswordCodeNotification;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(DatabaseMigrations::class);

function selfChangeCode(User $recipient): string
{
    $notification = Notification::sent($recipient, TenantPasswordCodeNotification::class)->last();
    if ($notification === null) {
        throw new LogicException('The synthetic password change notification was not sent.');
    }
    $text = implode(' ', $notification->toMail($recipient)->introLines);
    if (preg_match('/six-digit code is: ([0-9]{6})/', $text, $matches) !== 1) {
        throw new LogicException('The synthetic notification has no six-digit code.');
    }

    return $matches[1];
}

test('shop admin changes password using current password and emailed code', function (): void {
    Notification::fake();
    [$tenant, $admin] = provisionTestTenant('password_code_change', 'password-code-change.test');
    $base = 'http://password-code-change.test';
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($base.'/password/change')->assertRedirect($base.'/settings#account-password');
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post($base.'/password/code', ['current_password' => 'password'])
        ->assertRedirect($base.'/settings#account-password')
        ->assertSessionHas('password_change_challenge');
    Notification::assertSentTo($admin, TenantPasswordCodeNotification::class);
    $challenge = session('password_change_challenge');
    $password = 'Changed synthetic pass 123!';
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->put($base.'/password', [
            'challenge_id' => $challenge,
            'code' => selfChangeCode($admin),
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertRedirect($base.'/login');

    initializeTestTenant($tenant);
    expect(Hash::check($password, $admin->fresh()->password))->toBeTrue();
    $activity = DB::connection('central')->table('tenant_activity_logs')
        ->where('tenant_id', $tenant->id)->where('route_name', 'password.update')->sole();
    expect($activity->outcome)->toBe('completed')
        ->and($activity->details)->not->toContain('password', $password, 'Changed synthetic pass 123!');
});

test('wrong current password does not issue a code and direct password update is rejected', function (): void {
    Notification::fake();
    [$tenant, $admin] = provisionTestTenant('password_code_invalid', 'password-code-invalid.test');
    $base = 'http://password-code-invalid.test';
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post($base.'/password/code', ['current_password' => 'incorrect'])
        ->assertSessionHasErrors('current_password');
    Notification::assertNothingSent();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->put($base.'/password', [
            'current_password' => 'password',
            'password' => 'Bypass synthetic pass 123!',
            'password_confirmation' => 'Bypass synthetic pass 123!',
        ])->assertSessionHasErrors();
    initializeTestTenant($tenant);
    expect(Hash::check('Bypass synthetic pass 123!', $admin->fresh()->password))->toBeFalse();
});

test('staff cannot request an own password change code', function (): void {
    Notification::fake();
    [$tenant] = provisionTestTenant('password_code_staff', 'password-code-staff.test');
    initializeTestTenant($tenant);
    $staff = User::create([
        'name' => 'Synthetic cashier', 'email' => 'cashier-change@example.test',
        'password' => 'staff-password', 'role' => 'cashier', 'is_active' => true,
    ]);
    tenancy()->end();
    $base = 'http://password-code-staff.test';
    $this->actingAs($staff, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($base.'/password/change')->assertForbidden();
    $this->actingAs($staff, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post($base.'/password/code', ['current_password' => 'staff-password'])->assertForbidden();
    Notification::assertNothingSent();
});
