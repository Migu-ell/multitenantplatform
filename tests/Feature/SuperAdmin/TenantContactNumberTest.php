<?php

use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

test('tenant creation requires a contact number and normalizes valid Philippine mobile numbers', function (): void {
    Queue::fake();
    $suffix = Str::lower(Str::random(10));
    $tenantEmail = "contact-store-{$suffix}@example.test";
    $centralUser = tenantContactCentralUser($suffix);
    $tenant = null;

    try {
        $payload = [
            'shop_name' => "Contact Store {$suffix}",
            'business_address' => 'Manila',
            'owner_name' => 'Maria Santos',
            'email' => $tenantEmail,
            'phone_number' => '+63 917-123-4567',
            'username' => null,
            'password' => 'temporary-password',
            'subscription_tier' => 'starter',
            'status' => 'inactive',
        ];
        $attemptCount = TenantProvisioningAttempt::query()->count();

        foreach (['missing', 'blank'] as $case) {
            $invalidPayload = $payload;

            if ($case === 'missing') {
                unset($invalidPayload['phone_number']);
            } else {
                $invalidPayload['phone_number'] = '   ';
            }

            $this->actingAs($centralUser, 'central')
                ->post(route('admin.tenants.store'), $invalidPayload)
                ->assertSessionHasErrors(['phone_number' => 'Enter a contact number.']);

            expect(Tenant::query()->where('email', $tenantEmail)->exists())->toBeFalse()
                ->and(TenantProvisioningAttempt::query()->count())->toBe($attemptCount);
            Queue::assertNothingPushed();
        }

        $this->actingAs($centralUser, 'central')
            ->post(route('admin.tenants.store'), $payload)
            ->assertRedirect(route('admin.tenants.index'))
            ->assertSessionHasNoErrors();

        $tenant = Tenant::query()->where('email', $tenantEmail)->firstOrFail();

        expect($tenant->phone_number)->toBe('09171234567');
    } finally {
        $tenant ??= Tenant::query()->where('email', $tenantEmail)->first();

        if ($tenant !== null) {
            $tenant->forceFill(['current_provisioning_attempt_id' => null])->save();
            $tenant->provisioningAttempts()->delete();
            $tenant->delete();
        }

        $centralUser->delete();
    }
});

test('tenant updates require a contact number and reject invalid formats without changing details', function (): void {
    $suffix = Str::lower(Str::random(10));
    $centralUser = tenantContactCentralUser($suffix);
    $tenant = Tenant::query()->create([
        'id' => "contact-update-{$suffix}",
        'shop_name' => "Contact Update {$suffix}",
        'owner_name' => 'Maria Santos',
        'email' => "contact-update-{$suffix}@example.test",
        'phone_number' => null,
        'username' => 'legacy-display-only',
        'status' => 'inactive',
        'requested_status' => 'inactive',
    ]);

    try {
        $payload = [
            'shop_name' => $tenant->shop_name,
            'business_address' => null,
            'owner_name' => $tenant->owner_name,
            'phone_number' => '+63 (998) 765-4321',
            'username' => 'ignored-tenant-login',
            'status' => 'inactive',
        ];

        $this->actingAs($centralUser, 'central')
            ->put(route('admin.tenants.update', $tenant), $payload)
            ->assertRedirect(route('admin.tenants.index'))
            ->assertSessionHasNoErrors();

        expect($tenant->fresh()->phone_number)->toBe('09987654321')
            ->and($tenant->fresh()->username)->toBe('legacy-display-only');

        $originalDetails = $tenant->fresh()->only([
            'shop_name', 'owner_name', 'business_address', 'phone_number', 'status', 'requested_status',
        ]);

        foreach (['missing', 'blank'] as $case) {
            $invalidPayload = [
                ...$payload,
                'shop_name' => 'Changed Shop',
                'owner_name' => 'Changed Owner',
                'business_address' => 'Changed Address',
            ];

            if ($case === 'missing') {
                unset($invalidPayload['phone_number']);
            } else {
                $invalidPayload['phone_number'] = '   ';
            }

            $this->actingAs($centralUser, 'central')
                ->from(route('admin.tenants.edit', $tenant))
                ->put(route('admin.tenants.update', $tenant), $invalidPayload)
                ->assertRedirect(route('admin.tenants.edit', $tenant))
                ->assertSessionHasErrors(['phone_number' => 'Enter a contact number.']);

            expect($tenant->fresh()->only(array_keys($originalDetails)))->toBe($originalDetails);
        }

        $this->actingAs($centralUser, 'central')
            ->from(route('admin.tenants.edit', $tenant))
            ->put(route('admin.tenants.update', $tenant), [
                ...$payload,
                'phone_number' => '+6309987654321',
            ])
            ->assertRedirect(route('admin.tenants.edit', $tenant))
            ->assertSessionHasErrors([
                'phone_number' => 'Enter a Philippine mobile number such as 09171234567 or +63 917 123 4567.',
            ]);

        expect($tenant->fresh()->phone_number)->toBe('09987654321');
    } finally {
        $tenant->delete();
        $centralUser->delete();
    }
});

function tenantContactCentralUser(string $suffix): CentralUser
{
    return CentralUser::query()->create([
        'name' => 'Contact Operator',
        'email' => "contact-operator-{$suffix}@example.test",
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);
}
