<?php

use App\Models\User;
use App\Notifications\TenantPasswordCodeNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

test('missing sender or SMTP host returns a visible form error without issuing a code', function (string $missing): void {
    Notification::fake();
    [$tenant, $admin] = provisionTestTenant('mail_config_'.Str::lower(Str::random(6)), 'mail-config-'.Str::lower(Str::random(6)).'.test');
    $base = 'http://'.$tenant->domains->first()->domain;
    $originalPassword = $admin->getAuthPassword();
    config()->set('mail.default', 'smtp');
    config()->set('mail.mailers.smtp.host', $missing === 'host' ? '' : 'smtp.example.test');
    config()->set('mail.from.address', $missing === 'sender' ? '' : 'sender@example.test');

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->from($base.'/settings#account-password')
        ->post($base.'/password/code', ['current_password' => 'password'])
        ->assertRedirect($base.'/settings#account-password')
        ->assertSessionHasErrors('code')
        ->assertSessionMissing('password_change_challenge')
        ->assertSessionMissing('_old_input.current_password');
    $response = $this->withCookie(config('session.cookie'), session()->getId())->get($base.'/settings')->assertOk()->assertViewIs('app.settings.index');
    expect($response->original->gatherData()['errors']->get('code'))->not->toBeEmpty();
    $response->assertSee('We could not send the verification email.');
    Notification::assertNothingSent();
    initializeTestTenant($tenant);
    expect($admin->fresh()->getAuthPassword())->toBe($originalPassword);
    expect(app('password-code.cache')->get('tenant-password-code:active:'.$tenant->id.':self_change:'.$admin->id.':'.$admin->id))->toBeNull();
})->with(['host', 'sender']);

test('delivery exceptions are sanitized and a failed request can be retried successfully', function (): void {
    [$tenant, $admin] = provisionTestTenant('mail_retry_'.Str::lower(Str::random(6)), 'mail-retry-'.Str::lower(Str::random(6)).'.test');
    $base = 'http://'.$tenant->domains->first()->domain;
    $originalPassword = $admin->getAuthPassword();
    Log::spy();
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Private provider debug with a synthetic code 123456 and sender@example.test.'));

    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->from($base.'/settings#account-password')
        ->post($base.'/password/code', ['current_password' => 'password'])
        ->assertRedirect($base.'/settings#account-password')
        ->assertSessionHasErrors('code')
        ->assertSessionMissing('password_change_challenge');
    Log::shouldHaveReceived('warning')->once()->with('Security code email is unavailable.', [
        'reason' => 'delivery_failed', 'exception_class' => RuntimeException::class,
    ]);
    $this->withCookie(config('session.cookie'), session()->getId())->get($base.'/settings')->assertOk()->assertViewIs('app.settings.index')
        ->assertSee('We could not send the verification email.')
        ->assertDontSee('Private provider debug')
        ->assertDontSee('123456');
    $key = 'tenant-password-code:active:'.$tenant->id.':self_change:'.$admin->id.':'.$admin->id;
    expect(app('password-code.cache')->get($key))->toBeNull()
        ->and(app('password-code.cache')->get($key.':resend'))->toBeNull();

    Notification::fake();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post($base.'/password/code', ['current_password' => 'password'])
        ->assertRedirect($base.'/settings#account-password')
        ->assertSessionHas('password_change_challenge')
        ->assertSessionHasNoErrors();
    Notification::assertSentTo($admin, TenantPasswordCodeNotification::class);
    initializeTestTenant($tenant);
    expect($admin->fresh()->getAuthPassword())->toBe($originalPassword);
});

test('failed staff delivery is visible and does not change either account', function (): void {
    [$tenant, $admin] = provisionTestTenant('mail_staff_'.Str::lower(Str::random(6)), 'mail-staff-'.Str::lower(Str::random(6)).'.test');
    initializeTestTenant($tenant);
    $staff = User::create(['name' => 'Synthetic cashier', 'username' => 'synthetic.cashier', 'password' => 'staff-password', 'role' => 'cashier', 'is_active' => true]);
    $originalPasswords = [$admin->getAuthPassword(), $staff->getAuthPassword()];
    tenancy()->end();
    $base = 'http://'.$tenant->domains->first()->domain;
    config()->set('mail.from.address', '');
    Notification::fake();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->from($base.'/staff/'.$staff->id.'/password')
        ->post($base.'/staff/'.$staff->id.'/password/code')
        ->assertRedirect($base.'/staff/'.$staff->id.'/password')
        ->assertSessionHasErrors('code')
        ->assertSessionMissing('staff_password_challenge_'.$staff->id);
    $this->withCookie(config('session.cookie'), session()->getId())->get($base.'/staff/'.$staff->id.'/password')->assertOk()
        ->assertSee('We could not send the verification email.');
    Notification::assertNothingSent();
    initializeTestTenant($tenant);
    expect([$admin->fresh()->getAuthPassword(), $staff->fresh()->getAuthPassword()])->toBe($originalPasswords);
});

test('public recovery retains its generic response when email delivery fails', function (): void {
    [$tenant, $admin] = provisionTestTenant('mail_public_'.Str::lower(Str::random(6)), 'mail-public-'.Str::lower(Str::random(6)).'.test');
    $base = 'http://'.$tenant->domains->first()->domain;
    config()->set('mail.from.address', '');
    Notification::fake();
    $this->post($base.'/forgot-password', ['email' => $admin->email])
        ->assertRedirect($base.'/reset-password')->assertSessionHasNoErrors();
    $knownStatus = session('status');
    $this->post($base.'/forgot-password', ['email' => 'unknown@example.test'])
        ->assertRedirect($base.'/reset-password')->assertSessionHas('status', $knownStatus);
    Notification::assertNothingSent();
});

test('failed email-change delivery retains the proposed address and a visible error', function (): void {
    [$tenant, $admin] = provisionTestTenant('mail_email_'.Str::lower(Str::random(6)), 'mail-email-'.Str::lower(Str::random(6)).'.test');
    $base = 'http://'.$tenant->domains->first()->domain;
    $originalEmail = $admin->email;
    config()->set('mail.from.address', '');
    Notification::fake();
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->from($base.'/settings')
        ->post($base.'/profile/email-code', ['new_email' => 'proposed@example.test'])
        ->assertRedirect($base.'/settings')
        ->assertSessionHasErrors('code')
        ->assertSessionMissing('profile_email_challenge');
    $this->withCookie(config('session.cookie'), session()->getId())
        ->get($base.'/settings')->assertOk()
        ->assertSee('We could not send the verification email.')
        ->assertSee('value="proposed@example.test"', false);
    Notification::assertNothingSent();
    initializeTestTenant($tenant);
    expect($admin->fresh()->email)->toBe($originalEmail);
});

test('a configured SMTP URL remains supported when the separate host setting is blank', function (): void {
    Notification::fake();
    [$tenant, $admin] = provisionTestTenant('mail_url_'.Str::lower(Str::random(6)), 'mail-url-'.Str::lower(Str::random(6)).'.test');
    $base = 'http://'.$tenant->domains->first()->domain;
    config()->set('mail.default', 'smtp');
    config()->set('mail.mailers.smtp.host', '');
    config()->set('mail.mailers.smtp.url', 'smtp://smtp.example.test:587');
    config()->set('mail.from.address', 'sender@example.test');
    $this->actingAs($admin, 'web')->withSession(['tenant_context_id' => $tenant->id])
        ->post($base.'/password/code', ['current_password' => 'password'])
        ->assertRedirect($base.'/settings#account-password')
        ->assertSessionHas('password_change_challenge')->assertSessionHasNoErrors();
    Notification::assertSentTo($admin, TenantPasswordCodeNotification::class);
});
