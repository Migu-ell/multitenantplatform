<?php

use App\Models\User;

test('an active tenant root sends guests to its login page', function (): void {
    [$tenant] = provisionTestTenant('root-guest', 'root-guest.test');

    $this->get('http://'.$tenant->domains->first()->domain.'/')
        ->assertRedirect('http://root-guest.test/login');
});

test('an active tenant root sends each signed-in role to the shared dashboard', function (): void {
    [$tenant, $manager] = provisionTestTenant('root-roles', 'root-roles.test');
    initializeTestTenant($tenant);
    $cashier = User::create([
        'name' => 'Synthetic Cashier',
        'email' => 'cashier@root-roles.test',
        'password' => 'password',
        'role' => 'cashier',
        'is_active' => true,
    ]);
    $technician = User::create([
        'name' => 'Synthetic Technician',
        'email' => 'technician@root-roles.test',
        'password' => 'password',
        'role' => 'technician',
        'is_active' => true,
    ]);
    tenancy()->end();

    foreach ([$manager, $cashier, $technician] as $user) {
        $this->actingAs($user, 'web')
            ->withSession(['tenant_context_id' => $tenant->id])
            ->get('http://root-roles.test/')
            ->assertRedirect('http://root-roles.test/dashboard');
    }
});

test('central and unknown hosts keep their existing root boundaries', function (): void {
    $this->get('http://localhost/')->assertOk();
    $this->get('http://unknown.localhost/')->assertNotFound();
});
