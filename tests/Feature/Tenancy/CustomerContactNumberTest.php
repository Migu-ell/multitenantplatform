<?php

use App\Models\Customer;
use Illuminate\Support\Str;

test('shop admins can create and update customers with normalized Philippine mobile numbers', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        customerContactTenantId('normalize'),
        customerContactDomain('normalize'),
    );
    $baseUrl = customerContactBaseUrl($tenant);

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->post($baseUrl.'/customers', [
            'name' => 'Maria Santos',
            'email' => 'maria.santos@example.test',
            'contact_number' => '+63 917-123-4567',
        ])
        ->assertRedirect($baseUrl.'/customers')
        ->assertSessionHasNoErrors();

    initializeTestTenant($tenant);
    $customer = Customer::query()->where('email', 'maria.santos@example.test')->firstOrFail();

    expect($customer->contact_number)->toBe('09171234567');
    tenancy()->end();

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->put($baseUrl.'/customers/'.$customer->getKey(), [
            'name' => 'Maria Santos',
            'email' => 'maria.santos@example.test',
            'contact_number' => '(0998) 765-4321',
        ])
        ->assertRedirect($baseUrl.'/customers')
        ->assertSessionHasNoErrors();

    initializeTestTenant($tenant);

    expect($customer->fresh()->contact_number)->toBe('09987654321');
});

test('customer routes reject unsupported phone formats without changing tenant data', function (): void {
    [$tenant, $admin] = provisionTestTenant(
        customerContactTenantId('reject'),
        customerContactDomain('reject'),
    );
    $baseUrl = customerContactBaseUrl($tenant);

    $this->actingAs($admin, 'web')
        ->withSession(['tenant_context_id' => $tenant->id])
        ->from($baseUrl.'/customers/create')
        ->post($baseUrl.'/customers', [
            'name' => 'Invalid Customer',
            'email' => 'invalid.customer@example.test',
            'contact_number' => '+6309171234567',
        ])
        ->assertRedirect($baseUrl.'/customers/create')
        ->assertSessionHasErrors([
            'contact_number' => 'Enter a Philippine mobile number such as 09171234567 or +63 917 123 4567.',
        ]);

    initializeTestTenant($tenant);

    expect(Customer::query()->where('email', 'invalid.customer@example.test')->exists())->toBeFalse();
});

function customerContactTenantId(string $label): string
{
    return 'phone_'.Str::slug($label, '_').'_'.Str::lower(Str::random(6));
}

function customerContactDomain(string $label): string
{
    return 'phone-'.Str::slug($label).'-'.Str::lower(Str::random(6)).'.test';
}

function customerContactBaseUrl(object $tenant): string
{
    return 'http://'.$tenant->domains->first()->domain;
}
