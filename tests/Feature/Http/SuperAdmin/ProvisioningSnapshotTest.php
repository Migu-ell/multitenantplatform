<?php

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Models\CentralUser;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('provisioning snapshots require an authenticated central superadmin', function (): void {
    $url = route('admin.tenants.provisioning-snapshot', ['ids' => ['snapshot-auth']]);

    $this->getJson($url)->assertUnauthorized();

    $centralStaff = CentralUser::query()->create([
        'name' => 'Central Staff',
        'email' => 'central-staff@example.test',
        'password' => 'password',
        'role' => 'shop_admin',
        'is_active' => true,
    ]);

    $this->actingAs($centralStaff, 'central')
        ->getJson($url)
        ->assertForbidden();
});

test('a web guard identity cannot cross into the central provisioning snapshot', function (): void {
    $webGuardIdentity = CentralUser::query()->create([
        'name' => 'Web Guard Impostor',
        'email' => 'web-guard-impostor@example.test',
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);

    $this->actingAs($webGuardIdentity, 'web')
        ->getJson(route('admin.tenants.provisioning-snapshot', ['ids' => ['snapshot-auth']]))
        ->assertUnauthorized();
});

test('a central superadmin receives ordered safe snapshots for known tenants only', function (): void {
    $admin = CentralUser::query()->create([
        'name' => 'Platform Admin',
        'email' => 'snapshot-admin@example.test',
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);
    $runningTenant = Tenant::query()->create([
        'id' => 'snapshot-running',
        'shop_name' => 'Running Shop',
        'owner_name' => 'Running Owner',
        'email' => 'running-owner@example.test',
        'status' => 'provisioning',
        'requested_status' => 'active',
    ]);
    $runningAttempt = TenantProvisioningAttempt::startForTenant(
        $runningTenant,
        1,
        'active',
        Hash::make('Running-password'),
    );
    $runningAttempt->forceFill([
        'state' => ProvisioningAttemptState::Running,
        'stage' => ProvisioningStage::Migrated,
        'claimed_at' => now(),
        'migrated_at' => now(),
    ])->save();
    $runningTenant->forceFill([
        'current_provisioning_attempt_id' => $runningAttempt->getKey(),
    ])->save();

    $idleTenant = Tenant::query()->create([
        'id' => 'snapshot-idle',
        'shop_name' => 'Idle Shop',
        'owner_name' => 'Idle Owner',
        'email' => 'idle-owner@example.test',
        'status' => 'inactive',
        'requested_status' => 'inactive',
    ]);

    $response = $this->actingAs($admin, 'central')->getJson(route(
        'admin.tenants.provisioning-snapshot',
        ['ids' => ['snapshot-idle', 'snapshot-missing', 'snapshot-running']],
    ));

    $response
        ->assertOk()
        ->assertJsonPath('meta.requested_count', 3)
        ->assertJsonPath('meta.returned_count', 2)
        ->assertJsonPath('data.0.id', $idleTenant->getTenantKey())
        ->assertJsonPath('data.0.attempt_state', null)
        ->assertJsonPath('data.0.current_stage', null)
        ->assertJsonPath('data.0.terminal', true)
        ->assertJsonPath('data.1.id', $runningTenant->getTenantKey())
        ->assertJsonPath('data.1.attempt_state', 'running')
        ->assertJsonPath('data.1.current_stage', 'migrated')
        ->assertJsonPath('data.1.terminal', false)
        ->assertJsonMissing(['id' => 'snapshot-missing']);

    expect(array_keys($response->json('data.0')))->toBe([
        'id',
        'status',
        'requested_status',
        'attempt_state',
        'current_stage',
        'error',
        'terminal',
        'timestamps',
    ])->and(array_keys($response->json('data.0.timestamps')))->toBe([
        'tenant_updated_at',
        'attempt_started_at',
        'attempt_updated_at',
        'completed_at',
        'failed_at',
    ])->and(array_keys($response->json('meta')))->toBe([
        'requested_count',
        'returned_count',
        'snapshot_at',
    ])->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Cache-Control'))->toContain('private');
});

test('failed snapshots expose only the sanctioned provisioning error', function (): void {
    $admin = CentralUser::query()->create([
        'name' => 'Failure Reviewer',
        'email' => 'failure-reviewer@example.test',
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);
    $rawFailure = 'SQLSTATE[HY000] mysql://root:secret@mysql/tenant_snapshot_secret';
    $adminPasswordHash = Hash::make('Never-return-this-password');
    $tenant = Tenant::query()->create([
        'id' => 'snapshot-failed',
        'shop_name' => 'Failed Shop',
        'owner_name' => 'Failed Owner',
        'email' => 'failed-owner@example.test',
        'status' => 'failed',
        'requested_status' => 'active',
        'provisioning_error' => $rawFailure,
    ]);
    $attempt = TenantProvisioningAttempt::startForTenant(
        $tenant,
        1,
        'active',
        $adminPasswordHash,
    );
    $attempt->forceFill([
        'state' => ProvisioningAttemptState::Failed,
        'stage' => ProvisioningStage::RuntimeGranted,
        'error_code' => ProvisioningErrorCode::UnexpectedFailure,
        'failed_at' => now(),
    ])->save();
    $tenant->forceFill([
        'current_provisioning_attempt_id' => $attempt->getKey(),
        'data' => [
            'tenancy_db_name' => 'tenant_snapshot_secret',
            'tenancy_db_username' => 'tenant_runtime_secret',
            'tenancy_db_password' => 'database-password-secret',
            'tenancy_db_url' => 'mysql://root:secret@mysql/tenant_snapshot_secret',
        ],
    ])->save();

    $response = $this->actingAs($admin, 'central')->getJson(route(
        'admin.tenants.provisioning-snapshot',
        ['ids' => [$tenant->getTenantKey()]],
    ));

    $response
        ->assertOk()
        ->assertJsonPath('data.0.error.code', ProvisioningErrorCode::UnexpectedFailure->value)
        ->assertJsonPath(
            'data.0.error.message',
            ProvisioningErrorCode::UnexpectedFailure->safeMessage(),
        )
        ->assertJsonPath('data.0.terminal', true);

    expect($response->getContent())
        ->not->toContain($rawFailure)
        ->not->toContain($adminPasswordHash)
        ->not->toContain('tenant_snapshot_secret')
        ->not->toContain('tenant_runtime_secret')
        ->not->toContain('database-password-secret')
        ->not->toContain('mysql://')
        ->not->toContain('SQLSTATE');
});

test('provisioning snapshot tenant ids are validated and capped', function (): void {
    $admin = CentralUser::query()->create([
        'name' => 'Validation Reviewer',
        'email' => 'validation-reviewer@example.test',
        'password' => 'password',
        'role' => 'super_admin',
        'is_active' => true,
    ]);

    $this->actingAs($admin, 'central')
        ->getJson(route('admin.tenants.provisioning-snapshot'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('ids');

    $this->actingAs($admin, 'central')
        ->getJson(route('admin.tenants.provisioning-snapshot', [
            'ids' => ['valid-id', 'valid-id'],
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('ids.1');

    $this->actingAs($admin, 'central')
        ->getJson(route('admin.tenants.provisioning-snapshot', [
            'ids' => ['tenant-id` OR 1=1'],
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('ids.0');

    $this->actingAs($admin, 'central')
        ->getJson(route('admin.tenants.provisioning-snapshot', [
            'ids' => array_map(fn (int $index): string => "tenant-{$index}", range(1, 51)),
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('ids');
});
