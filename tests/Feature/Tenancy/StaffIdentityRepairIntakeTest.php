<?php

use App\Models\Customer;
use App\Models\RepairJob;
use App\Models\User;

beforeEach(function (): void {
    [$this->tenant, $this->owner, $this->ownerPassword] = provisionTestTenant('staff-repair-intake', 'staff-repair-intake.test');
    $this->base = 'http://staff-repair-intake.test';
});

test('staff can be created with a username and no email then sign in by username', function (): void {
    $this->actingAs($this->owner, 'web')->withSession(['tenant_context_id' => $this->tenant->id])
        ->post($this->base.'/staff', [
            'name' => 'Synthetic technician', 'username' => '  Tech.One  ', 'role' => 'technician', 'password' => 'synthetic-password-123', 'password_confirmation' => 'synthetic-password-123',
        ])->assertRedirect()->assertSessionHasNoErrors();

    initializeTestTenant($this->tenant);
    $staff = User::where('username', 'tech.one')->firstOrFail();
    expect($staff->email)->toBeNull();
    tenancy()->end();

    auth('web')->logout();
    $this->post($this->base.'/login', ['email' => 'tech.one', 'password' => 'synthetic-password-123'])
        ->assertRedirect($this->base.'/staff-password/change');
    $this->assertAuthenticatedAs($staff, 'web');
});

test('new staff email cannot be used to sign in and old staff without usernames retain email access', function (): void {
    initializeTestTenant($this->tenant);
    $staff = User::create([
        'name' => 'Synthetic cashier', 'username' => 'cashier.one', 'email' => 'cashier@example.test',
        'password' => 'synthetic-password-123', 'role' => 'cashier', 'is_active' => true,
    ]);
    $legacy = User::create([
        'name' => 'Legacy cashier', 'email' => 'legacy@example.test',
        'password' => 'synthetic-password-123', 'role' => 'cashier', 'is_active' => true,
    ]);
    tenancy()->end();

    $this->post($this->base.'/login', ['email' => $staff->email, 'password' => 'synthetic-password-123'])
        ->assertSessionHasErrors('email');
    $this->assertGuest('web');
    $this->post($this->base.'/login', ['email' => $staff->username, 'password' => 'synthetic-password-123'])
        ->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($staff, 'web');
    auth('web')->logout();
    $this->post($this->base.'/login', ['email' => $legacy->email, 'password' => 'synthetic-password-123'])
        ->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($legacy, 'web');
});

test('owner cannot sign in by username and normalized duplicate staff usernames are rejected', function (): void {
    initializeTestTenant($this->tenant);
    $this->owner->update(['username' => 'shop.owner']);
    User::create(['name' => 'Existing staff', 'username' => 'cashier.one', 'password' => 'synthetic-password-123', 'role' => 'cashier', 'is_active' => true]);
    tenancy()->end();
    $this->post($this->base.'/login', ['email' => 'shop.owner', 'password' => $this->ownerPassword])->assertSessionHasErrors('email');
    $this->assertGuest('web');
    $this->actingAs($this->owner, 'web')->withSession(['tenant_context_id' => $this->tenant->id])
        ->post($this->base.'/staff', ['name' => 'Duplicate staff', 'username' => '  CASHIER.ONE  ', 'role' => 'cashier', 'password' => 'synthetic-password-123', 'password_confirmation' => 'synthetic-password-123'])
        ->assertSessionHasErrors('username');
});

test('identical staff usernames are bound to their own tenant during authentication', function (): void {
    initializeTestTenant($this->tenant);
    $firstStaff = User::create(['name' => 'First staff', 'username' => 'counter.one', 'password' => 'first-synthetic-password', 'role' => 'cashier', 'is_active' => true]);
    tenancy()->end();
    [$other] = provisionTestTenant('staff-repair-other', 'staff-repair-other.test');
    initializeTestTenant($other);
    User::create(['name' => 'Other staff', 'username' => 'counter.one', 'password' => 'other-synthetic-password', 'role' => 'cashier', 'is_active' => true]);
    tenancy()->end();
    $this->post($this->base.'/login', ['email' => 'COUNTER.ONE', 'password' => 'other-synthetic-password'])->assertSessionHasErrors('email');
    $this->assertGuest('web');
    $this->post($this->base.'/login', ['email' => 'COUNTER.ONE', 'password' => 'first-synthetic-password'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($firstStaff, 'web');
});

test('repair intake creates a contact and unassigned job together', function (): void {
    $this->actingAs($this->owner, 'web')->withSession(['tenant_context_id' => $this->tenant->id])
        ->post($this->base.'/repair-jobs', [
            'new_customer_name' => 'Synthetic walk-in',
            'new_customer_contact_number' => '+63 917 123 4567',
            'new_customer_address' => 'Synthetic pickup area',
            'device' => 'Old laptop', 'issue_description' => 'Won’t power on', 'status' => 'pending',
        ])->assertRedirect()->assertSessionHasNoErrors();

    initializeTestTenant($this->tenant);
    $job = RepairJob::with('customer')->firstOrFail();
    expect($job->technician_id)->toBeNull()
        ->and($job->customer->name)->toBe('Synthetic walk-in')
        ->and($job->customer->contact_number)->toBe('09171234567')
        ->and($job->customer->address)->toBe('Synthetic pickup area');
});

test('repair intake requires a contact method and preserves the existing customer selection', function (): void {
    initializeTestTenant($this->tenant);
    $customer = Customer::create(['name' => 'Existing synthetic customer', 'contact_number' => '09171234567']);
    tenancy()->end();

    $this->actingAs($this->owner, 'web')->withSession(['tenant_context_id' => $this->tenant->id])
        ->post($this->base.'/repair-jobs', ['new_customer_name' => 'No callback', 'device' => 'Laptop', 'status' => 'pending'])
        ->assertSessionHasErrors(['new_customer_contact_number', 'new_customer_email']);

    $this->actingAs($this->owner, 'web')->withSession(['tenant_context_id' => $this->tenant->id])
        ->post($this->base.'/repair-jobs', ['customer_id' => $customer->id, 'device' => 'Laptop', 'status' => 'pending'])
        ->assertSessionHasNoErrors();

    initializeTestTenant($this->tenant);
    expect(Customer::count())->toBe(1)->and(RepairJob::firstOrFail()->customer_id)->toBe($customer->id);
});
