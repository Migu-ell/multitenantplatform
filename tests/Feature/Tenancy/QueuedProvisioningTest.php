<?php

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningStage;
use App\Enums\ProvisioningWorkflow;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\TenantDataCopy;
use App\Models\TenantProvisioningAttempt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

test('copy completion guard refuses to run without a global source freeze', function (): void {
    $maintenance = app()->maintenanceMode();
    $previousMaintenanceData = $maintenance->active() ? $maintenance->data() : null;
    $maintenance->deactivate();

    try {
        $this->artisan('tenancy:assert-copy-complete')
            ->expectsOutputToContain('SOURCE FREEZE REQUIRED')
            ->assertFailed();
    } finally {
        if ($previousMaintenanceData !== null) {
            $maintenance->activate($previousMaintenanceData);
        }
    }
});

test('copy completion guard aborts incomplete copies', function (): void {
    $central = DB::connection('central');
    $maintenance = app()->maintenanceMode();
    $previousMaintenanceData = $maintenance->active() ? $maintenance->data() : null;

    $central->beginTransaction();

    try {
        // The command intentionally evaluates the entire tenant registry. Hide any
        // pre-existing fixtures inside this transaction, then roll everything back.
        $central->table('tenant_data_copies')->delete();
        $central->table('domains')->delete();
        $central->table('tenants')->delete();

        $tenant = Tenant::query()->create([
            'id' => 'guard-'.Str::lower(Str::random(10)),
            'shop_name' => 'Guard Shop',
            'owner_name' => 'Guard Owner',
            'email' => 'guard-'.Str::lower(Str::random(10)).'@example.test',
            'status' => 'inactive',
        ]);
        $maintenance->activate(['time' => now()->timestamp, 'retry' => 60]);

        $this->artisan('tenancy:assert-copy-complete')
            ->expectsOutputToContain('CUTOVER ABORTED')
            ->assertFailed();

    } finally {
        $maintenance->deactivate();

        if ($previousMaintenanceData !== null) {
            $maintenance->activate($previousMaintenanceData);
        }

        if ($central->transactionLevel() > 0) {
            $central->rollBack();
        }
    }
});

test('pending tenant cannot be activated until provisioning completes', function (): void {
    $suffix = Str::lower(Str::random(10));
    $centralUser = CentralUser::query()->create([
        'name' => 'Activation Operator',
        'email' => "activation-operator-{$suffix}@example.test",
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);
    $tenant = Tenant::query()->create([
        'id' => "activation-{$suffix}",
        'shop_name' => 'Pending Activation',
        'owner_name' => 'Pending Owner',
        'email' => "activation-owner-{$suffix}@example.test",
        'status' => 'pending',
        'requested_status' => 'active',
    ]);

    $payload = [
        'shop_name' => 'Pending Activation',
        'business_address' => null,
        'owner_name' => 'Pending Owner',
        'phone_number' => null,
        'username' => null,
        'status' => 'active',
    ];

    try {
        $this->actingAs($centralUser, 'central')
            ->put(route('admin.tenants.update', $tenant), $payload)
            ->assertSessionHasErrors('status');

        expect($tenant->fresh()->status)->toBe('pending');

        [$readyTenant] = provisionTestTenant(
            "activation-ready-{$suffix}",
            "activation-ready-{$suffix}.example.test",
            [
                'shop_name' => 'Ready Activation',
                'email' => "activation-ready-{$suffix}@example.test",
            ],
        );
        $readyTenant->forceFill([
            'status' => 'inactive',
            'requested_status' => 'inactive',
        ])->save();
        $readyPayload = [
            'shop_name' => 'Ready Activation',
            'business_address' => null,
            'owner_name' => 'Test Owner',
            'phone_number' => '09171234567',
            'username' => null,
            'status' => 'active',
        ];

        $this->actingAs($centralUser, 'central')
            ->put(route('admin.tenants.update', $readyTenant), $readyPayload)
            ->assertRedirect(route('admin.tenants.index'));

        expect($readyTenant->fresh()->status)->toBe('active');
    } finally {
        $tenant->delete();
        $centralUser->delete();
    }
});

test('fabricated completed legacy copy cannot satisfy the activation invariant', function (): void {
    $suffix = Str::lower(Str::random(10));
    $tenant = Tenant::query()->create([
        'id' => "legacy-ready-{$suffix}",
        'shop_name' => 'Legacy Ready',
        'owner_name' => 'Legacy Owner',
        'email' => "legacy-ready-{$suffix}@example.test",
        'status' => 'inactive',
    ]);
    $attempt = null;
    $copy = null;

    try {
        $attemptId = (string) Str::uuid();
        $attempt = TenantProvisioningAttempt::startForTenant(
            $tenant,
            1,
            'active',
            Hash::make('Temporary-password'),
            ProvisioningWorkflow::LegacyCopy,
            $attemptId,
        );
        $copy = (new TenantDataCopy)->forceFill([
            'tenant_id' => $tenant->getTenantKey(),
            'run_uuid' => $attemptId,
            'provisioning_attempt_id' => $attemptId,
            'target_database' => $tenant->database()->getName(),
            'schema_version' => 'test-schema',
            'source_admin_user_id' => 1,
            'status' => 'completed',
            'source_counts' => ['users' => 1],
            'target_counts' => ['users' => 1],
            'source_checksums' => ['users' => 'same'],
            'target_checksums' => ['users' => 'same'],
            'verified_at' => now(),
            'completed_at' => now(),
        ]);
        $copy->save();

        expect(fn () => $tenant->activate())->toThrow(DomainException::class)
            ->and($tenant->fresh()->status)->toBe('inactive');
    } finally {
        $copy?->delete();
        $attempt?->delete();
        $tenant->delete();
    }
});

test('tenant lifecycle changes do not rewrite terminal provisioning intent', function (
    ProvisioningAttemptState $terminalState,
): void {
    $suffix = Str::lower(Str::random(10));
    $centralUser = CentralUser::query()->create([
        'name' => 'Lifecycle Operator',
        'email' => "lifecycle-operator-{$suffix}@example.test",
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);
    $tenant = Tenant::query()->create([
        'id' => "lifecycle-{$suffix}",
        'shop_name' => 'Lifecycle Shop',
        'owner_name' => 'Lifecycle Owner',
        'email' => "lifecycle-owner-{$suffix}@example.test",
        'status' => $terminalState === ProvisioningAttemptState::Succeeded ? 'active' : 'failed',
        'requested_status' => 'active',
    ]);
    $attempt = TenantProvisioningAttempt::startForTenant(
        $tenant,
        1,
        'active',
        Hash::make('Temporary-password'),
    );
    $attempt->forceFill([
        'state' => $terminalState,
        'stage' => $terminalState === ProvisioningAttemptState::Succeeded
            ? ProvisioningStage::Verified
            : ProvisioningStage::Claimed,
        'verified_at' => $terminalState === ProvisioningAttemptState::Succeeded ? now() : null,
        'completed_at' => $terminalState === ProvisioningAttemptState::Succeeded ? now() : null,
        'failed_at' => $terminalState === ProvisioningAttemptState::Failed ? now() : null,
    ])->save();
    $tenant->forceFill([
        'current_provisioning_attempt_id' => $attempt->getKey(),
        'provisioned_at' => $terminalState === ProvisioningAttemptState::Succeeded ? now() : null,
    ])->save();

    try {
        $payload = [
            'shop_name' => 'Lifecycle Shop',
            'business_address' => null,
            'owner_name' => 'Lifecycle Owner',
            'phone_number' => null,
            'username' => null,
            'status' => 'inactive',
        ];

        $this->actingAs($centralUser, 'central')
            ->put(route('admin.tenants.update', $tenant), $payload)
            ->assertRedirect(route('admin.tenants.index'));
        $this->actingAs($centralUser, 'central')
            ->delete(route('admin.tenants.destroy', $tenant))
            ->assertRedirect(route('admin.tenants.index'));

        expect($tenant->fresh()->requested_status)->toBe('inactive')
            ->and($tenant->fresh()->status)->toBe('inactive')
            ->and($attempt->fresh()->desired_status)->toBe('active')
            ->and(fn () => $attempt->fresh()->forceFill(['desired_status' => 'inactive'])->save())
            ->toThrow(LogicException::class, 'intent cannot be changed');
    } finally {
        $tenant->forceFill(['current_provisioning_attempt_id' => null])->save();
        $attempt->delete();
        $tenant->delete();
        $centralUser->delete();
    }
})->with([
    'succeeded attempt' => ProvisioningAttemptState::Succeeded,
    'failed attempt' => ProvisioningAttemptState::Failed,
]);

test('repair validation never flashes administrator password input', function (): void {
    $suffix = Str::lower(Str::random(10));
    $secret = substr($suffix, 0, 6);
    $centralUser = CentralUser::query()->create([
        'name' => 'Repair Operator',
        'email' => "repair-operator-{$suffix}@example.test",
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);
    $tenant = Tenant::query()->create([
        'id' => "repair-secret-{$suffix}",
        'shop_name' => 'Repair Secret',
        'owner_name' => 'Repair Owner',
        'email' => "repair-owner-{$suffix}@example.test",
        'status' => 'failed',
        'requested_status' => 'active',
    ]);

    try {
        $this->actingAs($centralUser, 'central')
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.repair', $tenant), [
                'admin_password' => $secret,
            ])
            ->assertRedirect(route('admin.tenants.index'))
            ->assertSessionHasErrors('admin_password');

        expect(session()->getOldInput())->not->toHaveKey('admin_password')
            ->and(json_encode(session()->all()))->not->toContain($secret);
    } finally {
        $tenant->delete();
        $centralUser->delete();
    }
});
