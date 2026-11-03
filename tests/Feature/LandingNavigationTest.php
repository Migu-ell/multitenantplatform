<?php

use App\Models\CentralUser;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('guests can find admin login and shop access information', function (): void {
    $this->get('/')->assertOk()
        ->assertSee('Admin login')->assertSee('/admin/login')
        ->assertSee('Access information')->assertSee('/register')
        ->assertDontSee('Capstone evaluation')->assertDontSee('Two shops with sample data')
        ->assertDontSee('Evaluation access');
    $this->get('/register')->assertOk()->assertSee('How shop access works')
        ->assertDontSee('evaluation')->assertDontSee('Request access');
});

test('a signed in superadmin can navigate from landing to the dashboard and access information', function (): void {
    $admin = CentralUser::create(['name' => 'Synthetic Admin', 'email' => 'landing-admin@example.test', 'password' => 'synthetic-password', 'role' => 'super_admin', 'is_active' => true]);
    $this->actingAs($admin, 'central')->get('/')->assertOk()
        ->assertSee('Admin dashboard')->assertSee(route('admin.dashboard'))
        ->assertSee('/register');
    $this->get('/register')->assertOk()->assertSee('How shop access works')
        ->assertSee('Admin dashboard')->assertSee(route('admin.dashboard'));
    auth()->shouldUse('web');
    $this->get('/admin/login')->assertRedirect(route('admin.dashboard'));
});
