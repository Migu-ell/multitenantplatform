<?php

use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;

uses(DatabaseMigrations::class);

test('email verification screen can be rendered', function () {
    [$tenant, $user] = provisionTestTenant('verify_screen', 'verify-screen.test');
    initializeTestTenant($tenant);
    $user->forceFill(['email_verified_at' => null])->save();
    tenancy()->end();

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->get('http://verify-screen.test/verify-email');

    $response->assertStatus(200);
});

test('email can be verified', function () {
    [$tenant, $user] = provisionTestTenant('verify_email', 'verify-email.test');
    initializeTestTenant($tenant);
    $user->forceFill(['email_verified_at' => null])->save();
    tenancy()->end();

    // Keep tenancy lifecycle listeners active while capturing only the
    // application event this request is expected to dispatch.
    Event::fake([Verified::class]);

    URL::forceRootUrl('http://verify-email.test');
    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)],
    );
    URL::forceRootUrl(config('app.url'));

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->get($verificationUrl);

    $response->assertRedirect('/dashboard?verified=1');
    initializeTestTenant($tenant);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    tenancy()->end();
    Event::assertDispatched(Verified::class);
});

test('email is not verified with invalid hash', function () {
    [$tenant, $user] = provisionTestTenant('verify_hash', 'verify-hash.test');
    initializeTestTenant($tenant);
    $user->forceFill(['email_verified_at' => null])->save();
    tenancy()->end();

    URL::forceRootUrl('http://verify-hash.test');
    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1('wrong-email')],
    );
    URL::forceRootUrl(config('app.url'));

    $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->get($verificationUrl)
        ->assertForbidden();

    initializeTestTenant($tenant);
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});
