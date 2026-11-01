<?php

use App\Models\CentralUser;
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

    $response
        ->assertSessionHas('tenant_context_id', 'auth_login')
        ->assertRedirect('/dashboard');

    $this->get('http://auth-login.test/dashboard')->assertOk();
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
    $response
        ->assertRedirect('http://auth-logout.test/login')
        ->assertHeader('Clear-Site-Data', '"cache", "storage"');
});

test('tenant PWA logout leaves storage cleanup to the guarded client before returning to tenant login', function () {
    [$tenant, $user] = provisionTestTenant('auth_pwa_logout', 'auth-pwa-logout.test');

    $response = $this
        ->actingAs($user, 'web')
        ->withSession(['tenant_context_id' => $tenant->getTenantKey()])
        ->withHeaders([
            'Accept' => 'application/json',
            'X-MAGJP-PWA-Logout' => '1',
        ])
        ->post('http://auth-pwa-logout.test/logout');

    $this->assertGuest('web');
    $response
        ->assertOk()
        ->assertJson(['redirect_to' => 'http://auth-pwa-logout.test/login'])
        ->assertHeader('Clear-Site-Data', '"cache"')
        ->assertHeaderMissing('Location');
});

test('central logout does not clear tenant browser storage', function () {
    $admin = CentralUser::query()->create([
        'name' => 'Central Logout Admin',
        'email' => 'central-logout@example.test',
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);

    $response = $this
        ->actingAs($admin, 'central')
        ->post('http://localhost/logout');

    $this->assertGuest('central');
    $response
        ->assertRedirect('http://localhost')
        ->assertHeaderMissing('Clear-Site-Data');
});

test('central JSON logout keeps the central landing redirect', function () {
    $admin = CentralUser::query()->create([
        'name' => 'Central JSON Logout Admin',
        'email' => 'central-json-logout@example.test',
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);

    $response = $this
        ->actingAs($admin, 'central')
        ->withHeader('Accept', 'application/json')
        ->post('http://localhost/logout');

    $this->assertGuest('central');
    $response
        ->assertRedirect('http://localhost')
        ->assertHeaderMissing('Clear-Site-Data');
});
