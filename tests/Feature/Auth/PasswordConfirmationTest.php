<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class);

test('confirm password screen can be rendered', function () {
    [$tenant, $user] = provisionTestTenant('password_confirm_screen', 'password-confirm-screen.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->get('http://password-confirm-screen.test/confirm-password');

    $response->assertStatus(200);
});

test('password can be confirmed', function () {
    [$tenant, $user, $password] = provisionTestTenant('password_confirm', 'password-confirm.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->post('http://password-confirm.test/confirm-password', ['password' => $password]);

    $response->assertRedirect();
    $response->assertSessionHasNoErrors();
});

test('password is not confirmed with invalid password', function () {
    [$tenant, $user] = provisionTestTenant('password_confirm_invalid', 'password-confirm-invalid.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->post('http://password-confirm-invalid.test/confirm-password', [
            'password' => 'wrong-password',
        ]);

    $response->assertSessionHasErrors();
});
