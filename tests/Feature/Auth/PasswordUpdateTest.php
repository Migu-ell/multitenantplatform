<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Hash;

uses(DatabaseMigrations::class);

test('password can be updated', function () {
    [$tenant, $user] = provisionTestTenant('password_update', 'password-update.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->from('http://password-update.test/profile')
        ->put('http://password-update.test/password', [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    initializeTestTenant($tenant);
    $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
});

test('correct password must be provided to update password', function () {
    [$tenant, $user] = provisionTestTenant('password_update_invalid', 'password-update-invalid.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->from('http://password-update-invalid.test/profile')
        ->put('http://password-update-invalid.test/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasErrorsIn('updatePassword', 'current_password')
        ->assertRedirect('/profile');
});
