<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;

uses(DatabaseMigrations::class);

test('invalid login shows its credential error once beside the field', function (): void {
    [, $admin] = provisionTestTenant('auth_feedback_login', 'auth-feedback-login.test');
    $base = 'http://auth-feedback-login.test';

    $this->from($base.'/login')->post($base.'/login', [
        'email' => $admin->email,
        'password' => 'incorrect synthetic password',
    ])->assertSessionHasErrors(['email' => __('auth.failed')]);

    $response = $this->withViewErrors(['email' => __('auth.failed')])->view('auth.login')
        ->assertSee(__('auth.failed'))
        ->assertDontSee('Please fix the following errors:')
        ->assertDontSee('data-error-summary', false);

    expect(substr_count((string) $response, e(__('auth.failed'))))->toBe(1);
});

test('recovery shows a compact minimum-length indicator without the guidance paragraph', function (): void {
    [, $admin] = provisionTestTenant('auth_feedback_recovery', 'auth-feedback-recovery.test');

    $this->withSession([
        'password_recovery_email' => $admin->email,
        'password_recovery_challenge' => (string) Str::uuid(),
        'password_recovery_resend_available_at' => now()->timestamp + 600,
    ])->get('http://auth-feedback-recovery.test/reset-password')->assertOk()
        ->assertSee('At least 12 characters')
        ->assertSee('data-password-length-cross', false)
        ->assertSee('data-password-length-check', false)
        ->assertDontSee('Uppercase letters, numbers and symbols are optional.')
        ->assertDontSee('data-error-summary', false);
});
