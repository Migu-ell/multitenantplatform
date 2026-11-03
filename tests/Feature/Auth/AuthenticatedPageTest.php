<?php

use App\Models\CentralUser;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class);

test('tenant page identity is private and changes with account permissions', function () {
    [$tenant, $user] = provisionTestTenant('page_identity', 'page-identity.test');
    $this->actingAs($user, 'web')->withSession(['tenant_context_id' => $tenant->getTenantKey()]);

    $response = $this->getJson('http://page-identity.test/auth/page-session');
    $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $identity = $response->json('identity');
    expect($identity)->toMatch('/^[a-f0-9]{64}$/');
    expect($this->getJson('http://page-identity.test/auth/page-session')->json('identity'))->toBe($identity);
    $this->get('http://page-identity.test/dashboard')->assertOk()->assertSee('magjp-authenticated-page');

    initializeTestTenant($tenant);
    $user->forceFill(['password' => bcrypt('changed password')])->save();
    tenancy()->end();
    $this->getJson('http://page-identity.test/auth/page-session')->assertUnauthorized();
    $this->actingAs($user, 'web')->withSession(['tenant_context_id' => $tenant->getTenantKey()]);
    $response = $this->getJson('http://page-identity.test/auth/page-session')->assertOk();
    $passwordIdentity = $response->json('identity');
    expect($passwordIdentity)->not->toBe($identity);

    initializeTestTenant($tenant);
    $user->forceFill(['role' => 'cashier'])->save();
    tenancy()->end();
    $roleResponse = $this->getJson('http://page-identity.test/auth/page-session')->assertOk();
    expect($roleResponse->json('identity'))->not->toBe($passwordIdentity);

    initializeTestTenant($tenant);
    $user->forceFill(['is_active' => false])->save();
    tenancy()->end();
    expect($this->getJson('http://page-identity.test/auth/page-session')->status())->not->toBe(200);
});

test('a probe after tenant logout is unauthorized', function () {
    [$tenant, $user] = provisionTestTenant('page_logout', 'page-logout.test');
    $this->actingAs($user, 'web')->withSession(['tenant_context_id' => $tenant->getTenantKey()]);
    $this->getJson('http://page-logout.test/auth/page-session')->assertOk();
    $this->post('http://page-logout.test/logout')->assertRedirect();
    $this->getJson('http://page-logout.test/auth/page-session')->assertUnauthorized();
});

test('page session endpoints reject guests', function () {
    provisionTestTenant('page_guest', 'page-guest.test');
    $this->getJson('http://page-guest.test/auth/page-session')->assertUnauthorized();
    $this->getJson('http://localhost/auth/page-session')->assertUnauthorized();
});

test('tenant page identity distinguishes users and rejects a mismatched tenant session', function () {
    [$tenant, $first] = provisionTestTenant('page_owners', 'page-owners.test');
    initializeTestTenant($tenant);
    $second = User::query()->create([
        'name' => 'Second User', 'email' => 'second-page@example.test',
        'password' => bcrypt('password'), 'role' => 'cashier', 'is_active' => true,
    ]);
    tenancy()->end();
    $this->actingAs($first, 'web')->withSession(['tenant_context_id' => $tenant->getTenantKey()]);
    $identity = $this->getJson('http://page-owners.test/auth/page-session')->json('identity');
    $this->actingAs($second, 'web');
    expect($this->getJson('http://page-owners.test/auth/page-session')->json('identity'))->not->toBe($identity);
    $this->withSession(['tenant_context_id' => 'another_tenant']);
    expect($this->getJson('http://page-owners.test/auth/page-session')->status())->not->toBe(200);
});

test('central page session returns an opaque identity', function () {
    $admin = CentralUser::query()->create([
        'name' => 'Page Admin', 'email' => 'page-admin@example.test',
        'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
    ]);
    $response = $this->actingAs($admin, 'central')->getJson('http://localhost/auth/page-session');
    $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($response->json('identity'))->toMatch('/^[a-f0-9]{64}$/');
});
