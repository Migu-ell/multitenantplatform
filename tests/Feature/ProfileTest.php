<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class);

test('profile page is displayed', function () {
    [$tenant, $user] = provisionTestTenant('profile_screen', 'profile-screen.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->get('http://profile-screen.test/profile');

    $response->assertRedirect('http://profile-screen.test/settings');
});

test('profile information can be updated', function () {
    [$tenant, $user] = provisionTestTenant('profile_update', 'profile-update.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->patch('http://profile-update.test/profile', [
            'name' => 'Test User',
            'email' => $user->email,
            'username' => 'forged-owner-login',
            'role' => 'super_admin',
            'is_active' => false,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/settings');

    initializeTestTenant($tenant);
    $user->refresh();

    $this->assertSame('Test User', $user->name);
    $this->assertSame($tenant->email, $user->email);
    $this->assertNull($user->username);
    $this->assertSame('shop_admin', $user->role);
    $this->assertTrue($user->is_active);
    $this->assertNull($user->email_verified_at);
});

test('email verification status is unchanged when the email address is unchanged', function () {
    [$tenant, $user] = provisionTestTenant('profile_verified', 'profile-verified.test');
    initializeTestTenant($tenant);
    $user->forceFill(['email_verified_at' => now()])->save();
    tenancy()->end();

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->patch('http://profile-verified.test/profile', [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/settings');

    initializeTestTenant($tenant);
    $this->assertNotNull($user->refresh()->email_verified_at);
});

test('owner cannot delete their account even with the correct password', function () {
    [$tenant, $user, $password] = provisionTestTenant('profile_delete', 'profile-delete.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->delete('http://profile-delete.test/profile', [
            'password' => $password,
        ]);

    $response->assertForbidden();

    $this->assertAuthenticatedAs($user, 'web');
    initializeTestTenant($tenant);
    $this->assertNotNull($user->fresh());
});

test('owner deletion is denied before password validation', function () {
    [$tenant, $user] = provisionTestTenant('profile_delete_invalid', 'profile-delete-invalid.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->from('http://profile-delete-invalid.test/profile')
        ->delete('http://profile-delete-invalid.test/profile', [
            'password' => 'wrong-password',
        ]);

    $response->assertForbidden()->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($user, 'web');
    initializeTestTenant($tenant);
    $this->assertNotNull($user->fresh());
});

test('owner email change still requires a current email code', function () {
    [$tenant, $user] = provisionTestTenant('profile_email_code', 'profile-email-code.test');

    $this->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->patch('http://profile-email-code.test/profile', [
            'name' => 'Renamed owner',
            'email' => 'new-owner@profile-email-code.test',
        ])
        ->assertSessionHasErrors('code');

    initializeTestTenant($tenant);
    expect($user->fresh()->name)->toBe('Test Owner')
        ->and($user->fresh()->email)->toBe($tenant->email);
});
