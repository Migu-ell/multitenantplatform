<?php

use App\Models\CentralUser;
use App\Models\User;
use App\Notifications\TenantPasswordCodeNotification;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;

uses(DatabaseMigrations::class);

function resetCodeFromMail(User $recipient): string
{
    $notification = Notification::sent($recipient, TenantPasswordCodeNotification::class)->last();
    expect($notification)->not->toBeNull();
    $mail = $notification->toMail($recipient);
    $lines = implode(' ', $mail->introLines);
    if (preg_match('/six-digit code is: ([0-9]{6})/', $lines, $matches) !== 1) {
        throw new LogicException('The synthetic security notification has no six-digit code.');
    }

    return $matches[1];
}

test('tenant password recovery uses an admin-only six-digit code and never writes broker tokens', function (): void {
    Notification::fake();
    [$tenant, $admin] = provisionTestTenant('reset_code_owner', 'reset-code-owner.test');
    $base = 'http://reset-code-owner.test';

    $this->get($base.'/forgot-password')->assertOk();
    $this->post($base.'/forgot-password', ['email' => $admin->email])
        ->assertRedirect($base.'/reset-password')
        ->assertSessionHas('password_recovery_email', $admin->email)
        ->assertSessionHas('password_recovery_challenge');
    Notification::assertSentTo($admin, TenantPasswordCodeNotification::class);
    $challenge = session('password_recovery_challenge');
    expect(is_string($challenge) && preg_match('/\A[0-9a-f-]{36}\z/', $challenge) === 1)->toBeTrue();
    $this->get($base.'/reset-password')->assertOk();

    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('password_reset_tokens'))->toBeFalse();
    tenancy()->end();
    expect(DB::connection('central')->table('password_reset_tokens')->count())->toBe(0);

    $password = 'New synthetic pass 123!';
    $correctCode = resetCodeFromMail($admin);
    $this->from($base.'/reset-password')->post($base.'/reset-password', [
        'email' => $admin->email,
        'challenge_id' => $challenge,
        'code' => $correctCode === '000000' ? '000001' : '000000',
        'password' => $password,
        'password_confirmation' => $password,
    ])->assertSessionHasErrors('code')->assertSessionMissing('_old_input.code');
    $this->post($base.'/reset-password', [
        'email' => $admin->email,
        'challenge_id' => $challenge,
        'code' => $correctCode,
        'password' => $password,
        'password_confirmation' => $password,
    ])->assertRedirect($base.'/login');
    initializeTestTenant($tenant);
    expect(Hash::check($password, $admin->fresh()->password))->toBeTrue()
        ->and(Schema::connection('tenant')->hasTable('password_reset_tokens'))->toBeFalse();
});

test('staff and unknown recovery requests have the same generic response and send no staff code', function (): void {
    Notification::fake();
    [$tenant, $admin] = provisionTestTenant('reset_code_generic', 'reset-code-generic.test');
    initializeTestTenant($tenant);
    $staff = User::create([
        'name' => 'Synthetic staff', 'email' => 'staff-reset@example.test',
        'password' => 'old staff pass', 'role' => 'cashier', 'is_active' => true,
    ]);
    tenancy()->end();
    $base = 'http://reset-code-generic.test';

    foreach ([$staff->email, 'unknown-reset@example.test'] as $email) {
        $this->post($base.'/forgot-password', ['email' => $email])
            ->assertRedirect($base.'/reset-password')
            ->assertSessionHas('password_recovery_challenge');
    }
    Notification::assertNothingSent();
    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('password_reset_tokens'))->toBeFalse()
        ->and(Hash::check('old staff pass', $staff->fresh()->password))->toBeTrue();
});

test('old tenant reset link route cannot change a password', function (): void {
    [$tenant, $admin] = provisionTestTenant('reset_code_legacy', 'reset-code-legacy.test');
    $base = 'http://reset-code-legacy.test';
    $this->get($base.'/reset-password/legacy-token')->assertRedirect($base.'/forgot-password');
    $this->post($base.'/reset-password', [
        'email' => $admin->email, 'token' => 'legacy-token',
        'password' => 'Invalid synthetic pass 123!',
        'password_confirmation' => 'Invalid synthetic pass 123!',
    ])->assertSessionHasErrors();
    initializeTestTenant($tenant);
    expect(Hash::check('Invalid synthetic pass 123!', $admin->fresh()->password))->toBeFalse();
});

test('central super admin password resets still use only the central broker', function (): void {
    $email = 'central-reset@example.test';
    $centralUser = CentralUser::query()->create([
        'name' => 'Central Reset Admin',
        'email' => $email,
        'password' => Hash::make('old-password'),
        'role' => 'super_admin',
        'is_active' => true,
    ]);
    [$tenant] = provisionTestTenant('central_reset_guard', 'central-reset-guard.test', ['email' => $email]);
    initializeTestTenant($tenant);
    $tenantPassword = User::query()->where('email', $email)->firstOrFail()->getAuthPassword();
    tenancy()->end();

    $token = Password::broker('central_users')->createToken($centralUser);
    expect(DB::connection('central')->table('password_reset_tokens')->where('email', $email)->count())->toBe(1);
    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('password_reset_tokens'))->toBeFalse()
        ->and(User::query()->where('email', $email)->firstOrFail()->getAuthPassword())->toBe($tenantPassword);
    tenancy()->end();

    $status = Password::broker('central_users')->reset([
        'email' => $email,
        'password' => 'new-central-password',
        'password_confirmation' => 'new-central-password',
        'token' => $token,
    ], function (CentralUser $user, string $password): void {
        $user->forceFill(['password' => Hash::make($password)])->save();
    });
    expect($status)->toBe(PasswordBroker::PASSWORD_RESET)
        ->and(Hash::check('new-central-password', $centralUser->fresh()->password))->toBeTrue()
        ->and(DB::connection('central')->table('password_reset_tokens')->where('email', $email)->count())->toBe(0);
    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('password_reset_tokens'))->toBeFalse()
        ->and(User::query()->where('email', $email)->firstOrFail()->getAuthPassword())->toBe($tenantPassword);
});
