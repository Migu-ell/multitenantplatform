<?php

use App\Actions\Sales\BuildOfflineOwnerKeyAction;
use App\Models\User;
use App\Notifications\AdministratorEmailConfirmationNotification;
use App\Notifications\TenantPasswordCodeNotification;
use App\Support\Auth\TenantPasswordChallenge;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

afterEach(function (): void {
    $this->travelBack();
});

function passwordCodeFixture(): array
{
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant('otp_'.$suffix, 'otp-'.$suffix.'.test');
    initializeTestTenant($tenant);
    $staff = User::create([
        'name' => 'Synthetic cashier', 'email' => 'cashier-'.$suffix.'@example.test',
        'password' => 'staff password', 'role' => 'cashier', 'is_active' => true,
    ]);

    return [$tenant, $admin, $staff];
}

function passwordCodeFromMail(User $recipient): string
{
    $notification = Notification::sent($recipient, TenantPasswordCodeNotification::class)->last();
    if ($notification === null) {
        throw new LogicException('No synthetic security notification was sent.');
    }
    $message = implode(' ', $notification->toMail($recipient)->introLines);
    if (preg_match('/six-digit code is: ([0-9]{6})/', $message, $matches) !== 1) {
        throw new LogicException('The synthetic security notification has no six-digit code.');
    }

    return $matches[1];
}

test('shop admin receives staff reset code and metadata updates cannot bypass it', function (): void {
    Notification::fake();
    [$tenant, $admin, $staff] = passwordCodeFixture();
    $original = ['name' => $staff->name, 'email' => $staff->email, 'role' => $staff->role, 'password' => $staff->getAuthPassword()];
    $base = 'http://'.$tenant->domains->first()->domain;
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->put($base.'/staff/'.$staff->id, [
            'name' => 'Changed without code', 'email' => 'changed@example.test',
            'role' => 'technician', 'password' => 'Bypass synthetic pass 123!',
        ])->assertSessionHasErrors('password');
    initializeTestTenant($tenant);
    $unchanged = $staff->fresh();
    expect([$unchanged->name, $unchanged->email, $unchanged->role, $unchanged->getAuthPassword()])
        ->toBe(array_values($original));
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post($base.'/staff/'.$staff->id.'/password/code')
        ->assertSessionHas('staff_password_challenge_'.$staff->id);
    Notification::assertSentTo($admin, TenantPasswordCodeNotification::class);
    Notification::assertNotSentTo($staff, TenantPasswordCodeNotification::class);
    $challenge = session('staff_password_challenge_'.$staff->id);
    $password = 'New synthetic staff pass 123!';
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post($base.'/staff/'.$staff->id.'/password', [
            'challenge_id' => $challenge,
            'code' => passwordCodeFromMail($admin),
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertRedirect($base.'/staff');
    initializeTestTenant($tenant);
    expect(Hash::check($password, $staff->fresh()->password))->toBeTrue();
});

test('admin email change requires code sent to the persisted old address', function (): void {
    Notification::fake();
    [$tenant, $admin] = passwordCodeFixture();
    $oldEmail = $admin->email;
    $base = 'http://'.$tenant->domains->first()->domain;
    tenancy()->end();

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->patch($base.'/profile', ['name' => $admin->name, 'email' => 'new-owner@example.test'])
        ->assertSessionHasErrors();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post($base.'/profile/email-code', ['new_email' => 'New-Owner@Example.Test'])
        ->assertSessionHas('profile_email_challenge')
        ->assertSessionHas('profile_new_email', 'new-owner@example.test');
    Notification::assertSentTo($admin, TenantPasswordCodeNotification::class);
    expect($admin->email)->toBe($oldEmail);
    $challenge = session('profile_email_challenge');
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->patch($base.'/profile', [
            'name' => $admin->name, 'email' => 'new-owner@example.test',
            'challenge_id' => $challenge, 'code' => passwordCodeFromMail($admin),
        ])->assertSessionHasNoErrors();
    initializeTestTenant($tenant);
    expect($admin->fresh()->email)->toBe($oldEmail);
    tenancy()->end();
    $pending = $tenant->fresh()->getAttribute('administrator_email_confirmation');
    expect($pending['status'])->toBe('pending')
        ->and($pending['email'])->toBe('new-owner@example.test');
    Notification::assertSentOnDemand(AdministratorEmailConfirmationNotification::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'new-owner@example.test');
});

test('codes are hashed in cache, expire, cap guesses and replace earlier challenges', function (): void {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-09 12:00:00', 'Asia/Manila'));
    [$tenant, $admin, $staff] = passwordCodeFixture();
    $codes = app(TenantPasswordChallenge::class);
    $first = $codes->issue($staff, 'staff_reset', $admin);
    $correct = passwordCodeFromMail($admin);
    $payload = app('password-code.cache')->get('tenant-password-code:challenge:'.$tenant->id.':'.$first);
    expect(is_array($payload))->toBeTrue()
        ->and(in_array($correct, array_values($payload), true))->toBeFalse()
        ->and(array_key_exists('code', $payload))->toBeFalse();

    $wrong = $correct === '000000' ? '000001' : '000000';
    for ($attempt = 0; $attempt < 5; $attempt++) {
        try {
            $codes->complete($first, $wrong, $staff, 'staff_reset', $admin, static fn () => null);
            $this->fail('A wrong synthetic code was accepted.');
        } catch (ValidationException) {
            // The attempt counter must survive each rejected submission.
        }
    }
    expect(app('password-code.cache')->get('tenant-password-code:challenge:'.$tenant->id.':'.$first))->toBeNull();

    $this->travel(61)->seconds();
    $second = $codes->issue($staff, 'staff_reset', $admin);
    expect($second)->not->toBe($first);
    $secondCode = passwordCodeFromMail($admin);
    $this->travel(61)->seconds();
    $third = $codes->issue($staff, 'staff_reset', $admin);
    expect($third)->not->toBe($second);
    expect(fn () => $codes->complete($second, $secondCode, $staff, 'staff_reset', $admin, static fn () => null))
        ->toThrow(ValidationException::class);
    $thirdCode = passwordCodeFromMail($admin);
    $this->travel(11)->minutes();
    expect(fn () => $codes->complete($third, $thirdCode, $staff, 'staff_reset', $admin, static fn () => null))
        ->toThrow(ValidationException::class);
    for ($sent = 3; $sent < 10; $sent++) {
        $codes->issue($staff, 'staff_reset', $admin);
        $this->travel(61)->seconds();
    }
    expect(fn () => $codes->issue($staff, 'staff_reset', $admin))
        ->toThrow(ValidationException::class);
});

test('failed mutation leaves code usable and successful completion consumes it once', function (): void {
    Notification::fake();
    [$tenant, $admin, $staff] = passwordCodeFixture();
    $codes = app(TenantPasswordChallenge::class);
    $challenge = $codes->issue($staff, 'staff_reset', $admin);
    $code = passwordCodeFromMail($admin);
    $oldPassword = $staff->getAuthPassword();
    expect(fn () => $codes->complete($challenge, $code, $staff, 'staff_reset', $admin, static function (User $target): void {
        $target->update(['password' => 'Rolled back synthetic pass 123!']);
        throw new RuntimeException('Synthetic transaction failure.');
    }))->toThrow(RuntimeException::class);
    expect($staff->fresh()->getAuthPassword())->toBe($oldPassword);

    $writes = 0;
    $codes->complete($challenge, $code, $staff, 'staff_reset', $admin, static function (User $target) use (&$writes): void {
        $writes++;
        $target->update(['password' => 'Committed synthetic pass 123!']);
    });
    expect($writes)->toBe(1)
        ->and(Hash::check('Committed synthetic pass 123!', $staff->fresh()->password))->toBeTrue();
    expect(fn () => $codes->complete($challenge, $code, $staff, 'staff_reset', $admin, static function () use (&$writes): void {
        $writes++;
    }))->toThrow(ValidationException::class);
    expect($writes)->toBe(1);
});

test('tenant, target, actor, purpose and proposed email are bound to the challenge', function (): void {
    Notification::fake();
    [$firstTenant, $admin, $staff] = passwordCodeFixture();
    $codes = app(TenantPasswordChallenge::class);
    $challenge = $codes->issue($staff, 'staff_reset', $admin);
    $code = passwordCodeFromMail($admin);
    $otherStaff = User::create([
        'name' => 'Other synthetic cashier', 'email' => 'other-staff@example.test',
        'password' => 'staff password', 'role' => 'cashier', 'is_active' => true,
    ]);
    expect(fn () => $codes->complete($challenge, $code, $otherStaff, 'staff_reset', $admin, static fn () => null))
        ->toThrow(ValidationException::class);
    expect(fn () => $codes->complete($challenge, $code, $staff, 'self_change', $admin, static fn () => null))
        ->toThrow(ValidationException::class);

    $emailChallenge = $codes->issue($admin, 'email_change', $admin, ['new_email' => 'first@example.test']);
    $emailCode = passwordCodeFromMail($admin);
    expect(fn () => $codes->complete($emailChallenge, $emailCode, $admin, 'email_change', $admin, static fn () => null, ['new_email' => 'second@example.test']))
        ->toThrow(ValidationException::class);

    tenancy()->end();
    $suffix = Str::lower(Str::random(8));
    [$otherTenant, $otherAdmin] = provisionTestTenant('otp_cross_'.$suffix, 'otp-cross-'.$suffix.'.test');
    initializeTestTenant($otherTenant);
    expect(fn () => $codes->complete($challenge, $code, $staff, 'staff_reset', $admin, static fn () => null))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $codes->complete($emailChallenge, $emailCode, $otherAdmin, 'email_change', $otherAdmin, static fn () => null, ['new_email' => 'first@example.test']))
        ->toThrow(ValidationException::class);
    initializeTestTenant($firstTenant);
    expect($staff->fresh()->role)->toBe('cashier');
});

test('stale account state rejects codes and old sessions while offline owner key remains stable', function (): void {
    Notification::fake();
    [$tenant, $admin, $staff] = passwordCodeFixture();
    $codes = app(TenantPasswordChallenge::class);
    $ownerKey = app(BuildOfflineOwnerKeyAction::class)->execute($tenant, $admin);
    $originalHash = $admin->getAuthPassword();
    $challenge = $codes->issue($staff, 'staff_reset', $admin);
    $code = passwordCodeFromMail($admin);
    $admin->update(['password' => 'Changed synthetic admin pass 123!']);
    expect(fn () => $codes->complete($challenge, $code, $staff, 'staff_reset', $admin, static fn () => null))
        ->toThrow(ValidationException::class);
    expect(app(BuildOfflineOwnerKeyAction::class)->execute($tenant, $admin->fresh()))->toBe($ownerKey);

    DB::connection('tenant')->table('users')->where('id', $admin->id)->update(['password' => $originalHash]);
    $admin->refresh();
    expect(fn () => $codes->complete($challenge, $code, $staff, 'staff_reset', $admin, static fn () => null))
        ->toThrow(ValidationException::class);
    tenancy()->end();
    $base = 'http://'.$tenant->domains->first()->domain;
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->get($base.'/dashboard')->assertOk();
    initializeTestTenant($tenant);
    $admin->fresh()->update(['password' => 'Session revoked synthetic pass 123!']);
    tenancy()->end();
    $this->get($base.'/dashboard')->assertRedirect($base.'/login');
});

test('actor and target email password role and active changes invalidate issued staff codes', function (): void {
    Notification::fake();
    [$tenant, $admin, $staff] = passwordCodeFixture();
    $codes = app(TenantPasswordChallenge::class);
    $changes = [
        [$admin, 'email', 'changed-admin@example.test'],
        [$admin, 'password', 'Changed synthetic admin pass 123!'],
        [$admin, 'role', 'cashier'],
        [$admin, 'is_active', false],
        [$staff, 'email', 'changed-staff@example.test'],
        [$staff, 'password', 'Changed synthetic staff pass 123!'],
        [$staff, 'role', 'shop_admin'],
        [$staff, 'is_active', false],
    ];

    foreach ($changes as [$account, $field, $replacement]) {
        $challenge = $codes->issue($staff, 'staff_reset', $admin);
        $code = passwordCodeFromMail($admin);
        $original = $account->getRawOriginal($field);
        $account->update([$field => $replacement]);
        $writes = 0;
        expect(fn () => $codes->complete($challenge, $code, $staff, 'staff_reset', $admin, static function () use (&$writes): void {
            $writes++;
        }))->toThrow(ValidationException::class);
        expect($writes)->toBe(0);
        DB::connection('tenant')->table('users')->where('id', $account->id)->update([$field => $original]);
        $admin->refresh();
        $staff->refresh();
        $this->travel(61)->seconds();
    }
});

test('mail delivery failure leaves no usable challenge and does not change the password', function (): void {
    [$tenant, $admin, $staff] = passwordCodeFixture();
    $before = $staff->getAuthPassword();
    Notification::shouldReceive('send')->andThrow(new RuntimeException('Synthetic mail failure.'));
    expect(fn () => app(TenantPasswordChallenge::class)->issue($staff, 'staff_reset', $admin))
        ->toThrow(ValidationException::class);
    $activeKey = 'tenant-password-code:active:'.$tenant->id.':staff_reset:'.$staff->id.':'.$admin->id;
    expect(app('password-code.cache')->get($activeKey))->toBeNull()
        ->and($staff->fresh()->getAuthPassword())->toBe($before);
});

test('email quota stays bounded across a clock hour boundary', function (): void {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-09 12:58:00', 'Asia/Manila'));
    [$tenant, $admin, $staff] = passwordCodeFixture();
    $cache = app('password-code.cache');
    $quotaKey = 'tenant-password-code:approver-hour:'.$tenant->id.':'.$admin->id;
    $cache->put($quotaKey, array_fill(0, 10, now()->timestamp), 3600);
    $this->travel(3)->minutes();
    expect(fn () => app(TenantPasswordChallenge::class)->issue($staff, 'staff_reset', $admin))
        ->toThrow(ValidationException::class);
    Notification::assertNothingSent();
});

test('logging mail transports cannot expose a security code', function (): void {
    Notification::fake();
    [$tenant, $admin, $staff] = passwordCodeFixture();
    foreach (['log', 'failover'] as $mailer) {
        config()->set('mail.default', $mailer);
        expect(fn () => app(TenantPasswordChallenge::class)->issue($staff, 'staff_reset', $admin))
            ->toThrow(ValidationException::class);
    }
    Notification::assertNothingSent();
});

test('an unrecordable wrong guess invalidates the code without changing the account', function (): void {
    Notification::fake();
    [$tenant, $admin, $staff] = passwordCodeFixture();
    $codes = app(TenantPasswordChallenge::class);
    $challenge = $codes->issue($staff, 'staff_reset', $admin);
    $correct = passwordCodeFromMail($admin);
    $cache = app('password-code.cache');
    $failing = Mockery::mock(Repository::class);
    $failing->shouldReceive('lock')->andReturnUsing(fn (...$arguments) => $cache->lock(...$arguments));
    $failing->shouldReceive('get')->andReturnUsing(fn (...$arguments) => $cache->get(...$arguments));
    $failing->shouldReceive('forget')->andReturnUsing(fn (...$arguments) => $cache->forget(...$arguments));
    $failing->shouldReceive('put')->andReturnFalse();
    app()->instance('password-code.cache', $failing);
    $wrong = $correct === '000000' ? '000001' : '000000';
    expect(fn () => $codes->complete($challenge, $wrong, $staff, 'staff_reset', $admin, static fn () => null))
        ->toThrow(LogicException::class);
    app()->instance('password-code.cache', $cache);
    expect(fn () => $codes->complete($challenge, $correct, $staff, 'staff_reset', $admin, static fn () => null))
        ->toThrow(ValidationException::class);
    expect(Hash::check('staff password', $staff->fresh()->password))->toBeTrue();
});
