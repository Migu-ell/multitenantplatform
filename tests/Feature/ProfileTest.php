<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class);

test('profile page is displayed', function () {
    [$tenant, $user] = provisionTestTenant('profile_screen', 'profile-screen.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->get('http://profile-screen.test/profile');

    $response->assertOk();
});

test('profile information can be updated', function () {
    [$tenant, $user] = provisionTestTenant('profile_update', 'profile-update.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->patch('http://profile-update.test/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    initializeTestTenant($tenant);
    $user->refresh();

    $this->assertSame('Test User', $user->name);
    $this->assertSame('test@example.com', $user->email);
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
        ->assertRedirect('/profile');

    initializeTestTenant($tenant);
    $this->assertNotNull($user->refresh()->email_verified_at);
});

test('user can delete their account', function () {
    [$tenant, $user, $password] = provisionTestTenant('profile_delete', 'profile-delete.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->delete('http://profile-delete.test/profile', [
            'password' => $password,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/');

    $this->assertGuest('web');
    initializeTestTenant($tenant);
    $this->assertNull($user->fresh());
});

test('correct password must be provided to delete account', function () {
    [$tenant, $user] = provisionTestTenant('profile_delete_invalid', 'profile-delete-invalid.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->from('http://profile-delete-invalid.test/profile')
        ->delete('http://profile-delete-invalid.test/profile', [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrorsIn('userDeletion', 'password')
        ->assertRedirect('/profile');

    initializeTestTenant($tenant);
    $this->assertNotNull($user->fresh());
});
