<?php

use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class);

test('login screen can be rendered', function () {
    provisionTestTenant('auth_screen', 'auth-screen.test');

    $response = $this->get('http://auth-screen.test/login');

    $response->assertStatus(200);
});

test('users can authenticate using the login screen', function () {
    [, $user, $password] = provisionTestTenant('auth_login', 'auth-login.test');

    $response = $this->post('http://auth-login.test/login', [
        'email' => $user->email,
        'password' => $password,
    ]);

    $this->assertAuthenticated('web');
    $response
        ->assertSessionHas('tenant_context_id', 'auth_login')
        ->assertRedirect('/dashboard');
});

test('users can not authenticate with invalid password', function () {
    [, $user] = provisionTestTenant('auth_invalid', 'auth-invalid.test');

    $this->post('http://auth-invalid.test/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest('web');
});

test('users can logout', function () {
    [$tenant, $user] = provisionTestTenant('auth_logout', 'auth-logout.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->post('http://auth-logout.test/logout');

    $this->assertGuest('web');
    $response->assertRedirect('http://localhost');
});
