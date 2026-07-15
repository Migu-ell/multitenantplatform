<?php

use App\Models\CentralUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class);

test('registration screen can be rendered', function () {
    $response = $this->get('http://localhost/register');

    $response->assertStatus(200);
});

test('registration is safely held for administrator provisioning', function () {
    $response = $this
        ->from('http://localhost/register')
        ->post('http://localhost/register', [
            'shop_name' => 'Pending Shop',
            'owner_name' => 'Test Owner',
            'email' => 'owner@example.com',
            'password' => 'should-not-be-stored',
        ]);

    $this->assertGuest('central');
    $this->assertGuest('web');
    expect(Tenant::query()->count())->toBe(0)
        ->and(CentralUser::query()->where('email', 'owner@example.com')->exists())->toBeFalse();

    $response
        ->assertRedirect('http://localhost/register')
        ->assertSessionHas('status', 'Self-service workspace provisioning is temporarily unavailable. Please contact the platform administrator.');
});
