<?php

use App\Models\CentralUser;
use App\Models\User;
use App\Notifications\TenantPasswordCodeNotification;
use App\Support\Auth\TenantPasswordChallenge;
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
    initializeTestTenant($tenant);
    expect(app(TenantPasswordChallenge::class)->resolveForgotPublicChallenge($admin->email, $challenge))->not->toBe($challenge);
    tenancy()->end();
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
        $publicId = session('password_recovery_challenge');
        $deadline = session('password_recovery_resend_available_at');
        $this->flushSession();
        $this->post($base.'/forgot-password', ['email' => $email])
            ->assertSessionHas('password_recovery_challenge', $publicId)
            ->assertSessionHas('password_recovery_resend_available_at', $deadline);
    }
    Notification::assertNothingSent();
    initializeTestTenant($tenant);
    expect(Schema::connection('tenant')->hasTable('password_reset_tokens'))->toBeFalse()
        ->and(Hash::check('old staff pass', $staff->fresh()->password))->toBeTrue();
});

test('forgot recovery keeps its code and deadline through blocked resend and session replacement', function (): void {
    Notification::fake();
    $this->travelTo(now()->startOfSecond());
    [, $admin] = provisionTestTenant('reset_code_cooldown', 'reset-code-cooldown.test');
    $base = 'http://reset-code-cooldown.test';

    $first = $this->post($base.'/forgot-password', ['email' => $admin->email]);
    $first->assertRedirect($base.'/reset-password');
    $challenge = session('password_recovery_challenge');
    $deadline = session('password_recovery_resend_available_at');
    expect($deadline)->toBe(now()->timestamp + 600);
    $code = resetCodeFromMail($admin);

    $this->travel(120)->seconds();
    $this->post($base.'/forgot-password', ['email' => $admin->email])
        ->assertRedirect($base.'/reset-password')
        ->assertSessionHas('password_recovery_challenge', $challenge)
        ->assertSessionHas('password_recovery_resend_available_at', $deadline);
    $this->get($base.'/reset-password')->assertOk()->assertViewHas('resendAvailableAt', $deadline);

    $this->flushSession();
    $this->post($base.'/forgot-password', ['email' => $admin->email])
        ->assertSessionHas('password_recovery_challenge', $challenge)
        ->assertSessionHas('password_recovery_resend_available_at', $deadline);
    Notification::assertSentToTimes($admin, TenantPasswordCodeNotification::class, 1);

    $password = 'abcdefghijkl';
    $this->post($base.'/reset-password', [
        'email' => $admin->email,
        'challenge_id' => $challenge,
        'code' => $code,
        'password' => $password,
        'password_confirmation' => $password,
    ])->assertRedirect($base.'/login');
});

test('forgot recovery permits a fresh code after ten minutes', function (): void {
    Notification::fake();
    $this->travelTo(now()->startOfSecond());
    [, $admin] = provisionTestTenant('reset_code_elapsed', 'reset-code-elapsed.test');
    $base = 'http://reset-code-elapsed.test';
    $this->post($base.'/forgot-password', ['email' => $admin->email]);
    $firstChallenge = session('password_recovery_challenge');
    $firstDeadline = session('password_recovery_resend_available_at');

    $this->travel(601)->seconds();
    $this->post($base.'/forgot-password', ['email' => $admin->email])
        ->assertRedirect($base.'/reset-password');
    expect(session('password_recovery_challenge'))->not->toBe($firstChallenge)
        ->and(session('password_recovery_resend_available_at'))->toBeGreaterThan($firstDeadline);
    Notification::assertSentToTimes($admin, TenantPasswordCodeNotification::class, 2);
});

test('used up code attempts do not rotate the public challenge or send another email during cooldown', function (): void {
    Notification::fake();
    [, $admin] = provisionTestTenant('reset_code_attempts', 'reset-code-attempts.test');
    $base = 'http://reset-code-attempts.test';
    $this->post($base.'/forgot-password', ['email' => $admin->email]);
    $publicId = session('password_recovery_challenge');
    $deadline = session('password_recovery_resend_available_at');
    $correctCode = resetCodeFromMail($admin);
    $wrongCode = $correctCode === '000000' ? '000001' : '000000';

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->post($base.'/reset-password', [
            'email' => $admin->email,
            'challenge_id' => $publicId,
            'code' => $wrongCode,
            'password' => 'abcdefghijkl',
            'password_confirmation' => 'abcdefghijkl',
        ])->assertSessionHasErrors('code');
    }

    $this->flushSession();
    $this->travel(61)->seconds();
    $this->post($base.'/forgot-password', ['email' => $admin->email])
        ->assertSessionHas('password_recovery_challenge', $publicId)
        ->assertSessionHas('password_recovery_resend_available_at', $deadline);
    Notification::assertSentToTimes($admin, TenantPasswordCodeNotification::class, 1);
});

test('a session issued before public challenge aliases can still use its valid code', function (): void {
    Notification::fake();
    [$tenant, $admin] = provisionTestTenant('reset_code_legacy_session', 'reset-code-legacy-session.test');
    initializeTestTenant($tenant);
    $challengeId = app(TenantPasswordChallenge::class)->issue($admin, 'forgot');
    tenancy()->end();
    $code = resetCodeFromMail($admin);
    $base = 'http://reset-code-legacy-session.test';

    $this->withSession([
        'password_recovery_email' => $admin->email,
        'password_recovery_challenge' => $challengeId,
    ])->post($base.'/reset-password', [
        'email' => $admin->email,
        'challenge_id' => $challengeId,
        'code' => $code,
        'password' => 'abcdefghijkl',
        'password_confirmation' => 'abcdefghijkl',
    ])->assertRedirect($base.'/login');
});

test('a legacy session retains its valid code when resend is blocked after rollout', function (): void {
    Notification::fake();
    [$tenant, $admin] = provisionTestTenant('reset_code_legacy_resend', 'reset-code-legacy-resend.test');
    initializeTestTenant($tenant);
    $challengeId = app(TenantPasswordChallenge::class)->issue($admin, 'forgot');
    tenancy()->end();
    $code = resetCodeFromMail($admin);
    $base = 'http://reset-code-legacy-resend.test';

    $this->withSession([
        'password_recovery_email' => $admin->email,
        'password_recovery_challenge' => $challengeId,
    ])->post($base.'/forgot-password', ['email' => $admin->email])
        ->assertRedirect($base.'/reset-password');
    $publicId = session('password_recovery_challenge');
    expect($publicId)->not->toBe($challengeId);
    Notification::assertSentToTimes($admin, TenantPasswordCodeNotification::class, 1);

    $this->post($base.'/reset-password', [
        'email' => $admin->email,
        'challenge_id' => $publicId,
        'code' => $code,
        'password' => 'abcdefghijkl',
        'password_confirmation' => 'abcdefghijkl',
    ])->assertRedirect($base.'/login');
});

test('forgot recovery accepts a corrected email and gives generic replies for unknown addresses', function (): void {
    Notification::fake();
    [, $admin] = provisionTestTenant('reset_code_correct', 'reset-code-correct.test');
    $base = 'http://reset-code-correct.test';
    $unknown = 'mistyped@example.test';

    $unknownResponse = $this->post($base.'/forgot-password', ['email' => $unknown]);
    $unknownResponse->assertRedirect($base.'/reset-password');
    $unknownStatus = session('status');
    $unknownDeadline = session('password_recovery_resend_available_at');
    $unknownChallenge = session('password_recovery_challenge');
    Notification::assertNothingSent();

    $this->post($base.'/forgot-password', ['email' => $unknown])
        ->assertSessionHas('password_recovery_challenge', $unknownChallenge)
        ->assertSessionHas('password_recovery_resend_available_at', $unknownDeadline);
    $this->flushSession();
    $this->post($base.'/forgot-password', ['email' => $unknown])
        ->assertSessionHas('password_recovery_challenge', $unknownChallenge)
        ->assertSessionHas('password_recovery_resend_available_at', $unknownDeadline);
    $this->post($base.'/forgot-password', ['email' => $admin->email])
        ->assertRedirect($base.'/reset-password')
        ->assertSessionHas('status', $unknownStatus)
        ->assertSessionHas('password_recovery_email', $admin->email);
    Notification::assertSentToTimes($admin, TenantPasswordCodeNotification::class, 1);
});

test('confirmation mismatch is assigned to the confirmation field and secrets are not flashed', function (): void {
    Notification::fake();
    [, $admin] = provisionTestTenant('reset_code_confirm', 'reset-code-confirm.test');
    $base = 'http://reset-code-confirm.test';
    $this->post($base.'/forgot-password', ['email' => $admin->email]);
    $challenge = session('password_recovery_challenge');
    $code = resetCodeFromMail($admin);

    $this->from($base.'/reset-password')->post($base.'/reset-password', [
        'email' => $admin->email,
        'challenge_id' => $challenge,
        'code' => $code,
        'password' => 'twelve letters',
        'password_confirmation' => 'another string',
    ])->assertSessionHasErrors('password_confirmation')
        ->assertSessionMissing('_old_input.password')
        ->assertSessionMissing('_old_input.password_confirmation')
        ->assertSessionMissing('_old_input.code');
});

test('forgot recovery accepts plain twelve and seventy-two character passwords within its stated bounds', function (): void {
    Notification::fake();
    [$tenant, $admin] = provisionTestTenant('reset_code_length', 'reset-code-length.test');
    $base = 'http://reset-code-length.test';
    $this->post($base.'/forgot-password', ['email' => $admin->email]);
    $challenge = session('password_recovery_challenge');
    $code = resetCodeFromMail($admin);

    foreach (['abcdefghijk', str_repeat('a', 73)] as $invalidPassword) {
        $this->post($base.'/reset-password', [
            'email' => $admin->email,
            'challenge_id' => $challenge,
            'code' => $code,
            'password' => $invalidPassword,
            'password_confirmation' => $invalidPassword,
        ])->assertSessionHasErrors('password');
    }

    $password = str_repeat('a', 72);
    $this->post($base.'/reset-password', [
        'email' => $admin->email,
        'challenge_id' => $challenge,
        'code' => $code,
        'password' => $password,
        'password_confirmation' => $password,
    ])->assertRedirect($base.'/login');
    initializeTestTenant($tenant);
    expect(Hash::check($password, $admin->fresh()->password))->toBeTrue();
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
