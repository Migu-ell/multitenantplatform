<?php

use App\Models\TenantSchemaDeployment;
use App\Services\Tenancy\TenantSchemaDeploymentRecorder;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('schema attestation works with read-only lifecycle rows and rejects stale attempts', function (): void {
    assertDestructiveTestEnvironment();

    [$tenant] = provisionTestTenant(
        'attest-privilege-'.Str::lower(Str::random(8)),
        'attest-privilege.localhost',
    );
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $tenantId = (string) $tenant->getTenantKey();
    $attemptId = (string) $attempt->getKey();
    $central = DB::connection('central');
    $central->table('tenant_schema_deployments')
        ->where('tenant_id', $tenantId)
        ->update(['migration_content_digest' => str_repeat('0', 64)]);
    $originalTenant = (array) $central->table('tenants')->where('id', $tenantId)->first();
    $originalAttempt = (array) $central->table('tenant_provisioning_attempts')->where('id', $attemptId)->first();

    // RefreshDatabase owns the initial central transaction. Publish this disposable
    // fixture so the separate restricted MySQL session can read it.
    $central->commit();

    $admin = DB::connection('tenant_provisioner');
    $pdo = $admin->getPdo();
    $username = 'attest_'.Str::lower(Str::random(16));
    $password = bin2hex(random_bytes(24));
    $account = $pdo->quote($username).'@'.$pdo->quote('%');
    $originalCentral = config('database.connections.central');
    $created = false;

    try {
        $admin->unprepared("CREATE USER {$account} IDENTIFIED BY ".$pdo->quote($password));
        $created = true;
        $admin->unprepared("GRANT SELECT ON `testing`.`tenants` TO {$account}");
        $admin->unprepared("GRANT SELECT ON `testing`.`tenant_provisioning_attempts` TO {$account}");
        $admin->unprepared("GRANT SELECT, INSERT, UPDATE, DELETE ON `testing`.`tenant_schema_deployments` TO {$account}");

        $restricted = $originalCentral;
        $restricted['username'] = $username;
        $restricted['password'] = $password;
        DB::purge('central');
        config()->set('database.connections.central', $restricted);

        foreach ([
            ['tenants', 'id', $tenantId],
            ['tenant_provisioning_attempts', 'id', $attemptId],
        ] as [$table, $key, $value]) {
            $denied = false;
            try {
                DB::connection('central')->select(
                    "SELECT `{$key}` FROM `{$table}` WHERE `{$key}` = ? FOR UPDATE",
                    [$value],
                );
            } catch (QueryException $exception) {
                expect((int) ($exception->errorInfo[1] ?? 0))->toBe(1142);
                $denied = true;
            }
            expect($denied)->toBeTrue();
        }

        $recorder = app(TenantSchemaDeploymentRecorder::class);
        $wrongAttempt = clone $attempt;
        $wrongAttempt->forceFill(['id' => (string) Str::uuid()]);
        expect(fn () => $recorder->record($tenant, $wrongAttempt))
            ->toThrow(RuntimeException::class, 'Tenant schema deployment lifecycle is stale.');

        $staleGeneration = clone $attempt;
        $staleGeneration->forceFill(['run_generation' => (int) $attempt->run_generation + 1]);
        expect(fn () => $recorder->record($tenant, $staleGeneration))
            ->toThrow(RuntimeException::class, 'Tenant schema deployment lifecycle is stale.');
        expect((string) TenantSchemaDeployment::query()->findOrFail($tenantId)->migration_content_digest)
            ->toBe(str_repeat('0', 64));

        $deployment = $recorder->record($tenant, $attempt);
        expect((string) $deployment->migration_content_digest)
            ->toBe((string) app(TenantMigrationRunner::class)->expectedEvidence()['checksum'])
            ->and((string) $deployment->provisioning_attempt_id)->toBe($attemptId)
            ->and((int) $deployment->run_generation)->toBe((int) $attempt->run_generation)
            ->and((string) $deployment->schema_fingerprint)->toMatch('/\A[a-f0-9]{64}\z/D');
    } finally {
        DB::purge('central');
        config()->set('database.connections.central', $originalCentral);
        if ($created) {
            $admin->unprepared("DROP USER IF EXISTS {$account}");
        }
    }

    expect((array) DB::connection('central')->table('tenants')->where('id', $tenantId)->first())
        ->toEqual($originalTenant)
        ->and((array) DB::connection('central')->table('tenant_provisioning_attempts')->where('id', $attemptId)->first())
        ->toEqual($originalAttempt);
});
