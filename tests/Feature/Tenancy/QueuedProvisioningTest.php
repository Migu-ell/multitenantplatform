<?php

use App\Actions\Tenancy\ProvisionTenant as ProvisionTenantAction;
use App\Jobs\ProvisionTenant;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\TenantDataCopy;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

test('central tenant creation commits pending state before dispatching a hashed provisioning job', function (): void {
    Queue::fake();
    $suffix = Str::lower(Str::random(10));
    $plainPassword = 'DoNotQueueThis!'.$suffix;
    $centralUser = CentralUser::query()->create([
        'name' => 'Provisioning Operator',
        'email' => "operator-{$suffix}@example.test",
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);

    try {
        $this->actingAs($centralUser, 'central')
            ->post(route('admin.tenants.store'), [
                'shop_name' => 'Queued Shop '.$suffix,
                'owner_name' => 'Queued Owner',
                'email' => "owner-{$suffix}@example.test",
                'phone_number' => '09171234567',
                'username' => 'queued-owner',
                'password' => $plainPassword,
                'status' => 'active',
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $tenant = Tenant::query()->where('email', "owner-{$suffix}@example.test")->firstOrFail();

        expect($tenant->status)->toBe('pending')
            ->and($tenant->requested_status)->toBe('active');

        Queue::assertPushed(ProvisionTenant::class, function (ProvisionTenant $job) use ($tenant, $plainPassword): bool {
            return $job->tenantId === $tenant->getTenantKey()
                && $job->queue === 'provisioning'
                && Hash::check($plainPassword, $job->adminPasswordHash)
                && ! str_contains(serialize($job), $plainPassword);
        });
    } finally {
        Tenant::query()->where('email', "owner-{$suffix}@example.test")->delete();
        $centralUser->delete();
    }
});

test('provisioning job is unique and records terminal failure state', function (): void {
    $tenant = Tenant::query()->create([
        'id' => 'failed-'.Str::lower(Str::random(10)),
        'shop_name' => 'Failed Shop',
        'owner_name' => 'Failed Owner',
        'email' => 'failed-'.Str::lower(Str::random(10)).'@example.test',
        'status' => 'pending',
        'requested_status' => 'active',
    ]);

    try {
        $job = new ProvisionTenant((string) $tenant->getTenantKey(), Hash::make('password'));

        expect($job)->toBeInstanceOf(ShouldBeUnique::class)
            ->and($job->uniqueId())->toBe('tenant:'.$tenant->getTenantKey())
            ->and($job->tries)->toBe(3)
            ->and($job->backoff())->toBe([60, 300, 900]);

        $job->failed(new RuntimeException('Database provisioning failed safely.'));

        $tenant->refresh();
        expect($tenant->status)->toBe('failed')
            ->and($tenant->provisioning_error)->toBe('Database provisioning failed safely.')
            ->and($tenant->provisioning_failed_at)->not->toBeNull()
            ->and(json_encode($tenant->getAttributes()))->not->toContain($job->adminPasswordHash);
    } finally {
        $tenant->delete();
    }
});

test('provisioning job transitions through provisioning to the requested status', function (): void {
    $tenant = Tenant::query()->create([
        'id' => 'transition-'.Str::lower(Str::random(10)),
        'shop_name' => 'Transition Shop',
        'owner_name' => 'Transition Owner',
        'email' => 'transition-'.Str::lower(Str::random(10)).'@example.test',
        'status' => 'pending',
        'requested_status' => 'active',
    ]);

    try {
        $action = Mockery::mock(ProvisionTenantAction::class);
        $action->shouldReceive('provision')
            ->once()
            ->withArgs(function (Tenant $receivedTenant, string $passwordHash) use ($tenant): bool {
                expect($receivedTenant->status)->toBe('provisioning');
                $receivedTenant->forceFill([
                    'status' => 'active',
                    'provisioned_at' => now(),
                ])->save();

                return $receivedTenant->is($tenant) && password_get_info($passwordHash)['algoName'] !== 'unknown';
            });

        (new ProvisionTenant((string) $tenant->getTenantKey(), Hash::make('password')))->handle($action);

        expect($tenant->fresh()->status)->toBe('active');
    } finally {
        $tenant->delete();
    }
});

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

        $tenant->forceFill(['provisioned_at' => now()])->save();

        $this->actingAs($centralUser, 'central')
            ->put(route('admin.tenants.update', $tenant), $payload)
            ->assertRedirect(route('admin.tenants.index'));

        expect($tenant->fresh()->status)->toBe('active');
    } finally {
        $tenant->delete();
        $centralUser->delete();
    }
});

test('completed verified legacy copy satisfies the activation invariant', function (): void {
    $suffix = Str::lower(Str::random(10));
    $tenant = Tenant::query()->create([
        'id' => "legacy-ready-{$suffix}",
        'shop_name' => 'Legacy Ready',
        'owner_name' => 'Legacy Owner',
        'email' => "legacy-ready-{$suffix}@example.test",
        'status' => 'inactive',
    ]);

    try {
        TenantDataCopy::query()->create([
            'tenant_id' => $tenant->getTenantKey(),
            'run_uuid' => (string) Str::uuid(),
            'target_database' => $tenant->database()->getName(),
            'schema_version' => 'test-schema',
            'status' => 'completed',
            'source_counts' => ['users' => 1],
            'target_counts' => ['users' => 1],
            'source_checksums' => ['users' => 'same'],
            'target_checksums' => ['users' => 'same'],
            'verified_at' => now(),
            'completed_at' => now(),
        ]);

        $tenant->activate();

        expect($tenant->fresh()->status)->toBe('active');
    } finally {
        $tenant->delete();
    }
});
