<?php

use App\Models\TenantDataCopy;
use App\Services\Tenancy\CutoverEvidenceAuthenticator;
use App\Support\Tenancy\DestructiveTenantTestGuard;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

test('retired shared-central copy commands are not registered while normal provisioning remains ready', function (): void {
    $commands = array_keys(Artisan::all());
    expect($commands)->not->toContain('tenancy:copy-central-data', 'tenancy:assert-copy-complete')
        ->and(config('database.connections.legacy_copy_source'))->toBeNull()
        ->and(config('tenancy.legacy_copy_source_connection'))->toBeNull()
        ->and(config('tenancy.legacy_copy_barrier_timeout'))->toBeNull()
        ->and(Schema::connection('central')->hasTable('tenant_data_copies'))->toBeTrue()
        ->and(Schema::connection('central')->hasTable('tenant_cutover_evidences'))->toBeTrue()
        ->and(Schema::connection('central')->hasTable('password_reset_tokens'))->toBeTrue();

    [$tenant] = provisionTestTenant(
        'copy_retired_'.Str::lower(Str::random(8)),
        'copy-retired-'.Str::lower(Str::random(8)).'.test',
    );
    expect($tenant->fresh()->isReadyForActivation())->toBeTrue()
        ->and($tenant->dataCopy()->exists())->toBeFalse();
});

test('retained signed legacy-copy evidence still controls readiness and remains immutable', function (): void {
    [$tenant, $copy, $record] = retiredCopySignedFixture();
    try {
        expect($tenant->fresh()->isReadyForActivation())->toBeTrue();

        $changed = $record->evidence;
        $changed['data']['source_counts']['users'] = 2;
        expect(fn () => $record->forceFill(['evidence' => $changed])->save())->toThrow(LogicException::class);
        expect(fn () => $record->delete())->toThrow(LogicException::class);
        expect(fn () => $copy->forceFill(['source_counts' => ['users' => 2]])->save())->toThrow(LogicException::class);

        DB::connection('central')->table('tenant_data_copies')->where('id', $copy->getKey())
            ->update(['cutover_evidence_id' => null]);
        expect($tenant->fresh()->isReadyForActivation())->toBeFalse();
    } finally {
        retiredCopyCleanup($tenant->getTenantKey());
    }
});

test('legacy-copy readiness rejects changed signed evidence and stale schema without a copier', function (): void {
    [$tenant, $copy, $record] = retiredCopySignedFixture();
    try {
        expect($tenant->fresh()->isReadyForActivation())->toBeTrue();

        DB::connection('central')->table('tenant_cutover_evidences')->where('id', $record->getKey())
            ->update(['evidence' => json_encode(['malformed' => true], JSON_THROW_ON_ERROR)]);
        expect($tenant->fresh()->isReadyForActivation())->toBeFalse();

        DB::connection('central')->table('tenant_cutover_evidences')->where('id', $record->getKey())
            ->update(['evidence' => json_encode($record->evidence, JSON_THROW_ON_ERROR)]);
        DB::connection('central')->table('tenant_schema_deployments')
            ->where('tenant_id', $tenant->getTenantKey())
            ->update(['migration_content_digest' => str_repeat('0', 64)]);
        expect($tenant->fresh()->isReadyForActivation())->toBeFalse()
            ->and($copy->fresh()->status)->toBe('completed');
    } finally {
        retiredCopyCleanup($tenant->getTenantKey());
    }
});

test('retained signing keys keep legacy readiness across rotation until the key is removed', function (): void {
    [$tenant] = retiredCopySignedFixture();
    $oldId = config('tenancy.cutover_evidence.current_key_id');
    $oldKey = config('tenancy.cutover_evidence.current_key');
    $previous = config('tenancy.cutover_evidence.previous_key_id');
    $previousKey = config('tenancy.cutover_evidence.previous_key');
    $retained = config('tenancy.cutover_evidence.retained_keys');
    try {
        config()->set('tenancy.cutover_evidence.current_key_id', 'synthetic-rotated');
        config()->set('tenancy.cutover_evidence.current_key', base64_encode(str_repeat('2', 32)));
        config()->set('tenancy.cutover_evidence.previous_key_id', $oldId);
        config()->set('tenancy.cutover_evidence.previous_key', $oldKey);
        config()->set('tenancy.cutover_evidence.retained_keys', []);
        expect($tenant->fresh()->isReadyForActivation())->toBeTrue();

        config()->set('tenancy.cutover_evidence.previous_key_id', null);
        config()->set('tenancy.cutover_evidence.previous_key', null);
        expect($tenant->fresh()->isReadyForActivation())->toBeFalse();
    } finally {
        config()->set('tenancy.cutover_evidence.current_key_id', $oldId);
        config()->set('tenancy.cutover_evidence.current_key', $oldKey);
        config()->set('tenancy.cutover_evidence.previous_key_id', $previous);
        config()->set('tenancy.cutover_evidence.previous_key', $previousKey);
        config()->set('tenancy.cutover_evidence.retained_keys', $retained);
        retiredCopyCleanup($tenant->getTenantKey());
    }
});

test('legacy readiness binds the copy to credential generation, run generation and tenant evidence', function (): void {
    [$tenant, $copy] = retiredCopySignedFixture();
    [$otherTenant, , $otherRecord] = retiredCopySignedFixture();
    $central = DB::connection('central');
    $credentialGeneration = (int) $copy->verified_credential_generation;
    $runGeneration = (int) $copy->run_generation;
    try {
        expect($tenant->fresh()->isReadyForActivation())->toBeTrue();
        $central->table('tenant_data_copies')->where('id', $copy->getKey())
            ->update(['verified_credential_generation' => $credentialGeneration + 1]);
        expect($tenant->fresh()->isReadyForActivation())->toBeFalse();
        $central->table('tenant_data_copies')->where('id', $copy->getKey())
            ->update(['verified_credential_generation' => $credentialGeneration, 'run_generation' => $runGeneration + 1]);
        expect($tenant->fresh()->isReadyForActivation())->toBeFalse();
        $central->table('tenant_data_copies')->where('id', $copy->getKey())
            ->update(['run_generation' => $runGeneration, 'cutover_evidence_id' => $otherRecord->getKey()]);
        expect($tenant->fresh()->isReadyForActivation())->toBeFalse()
            ->and($otherTenant->fresh()->isReadyForActivation())->toBeTrue();
    } finally {
        retiredCopyCleanup($tenant->getTenantKey());
        retiredCopyCleanup($otherTenant->getTenantKey());
    }
});

function retiredCopySignedFixture(): array
{
    $suffix = Str::lower(Str::random(8));
    [$tenant, $admin] = provisionTestTenant("legacy_compat_{$suffix}", "legacy-compat-{$suffix}.test");
    $attempt = $tenant->currentProvisioningAttempt()->firstOrFail();
    $credential = $tenant->runtimeDatabaseCredential()->firstOrFail();
    $database = MySqlTenantIdentifier::databaseNameFor($tenant);
    $migrationEvidence = app(TenantMigrationRunner::class)->verify($tenant);
    $counts = ['users' => 1];
    $checksums = ['users' => hash('sha256', 'synthetic-legacy-user')];
    $schemaVersion = 'synthetic-retained-copy';

    DB::connection('central')->table('tenant_provisioning_attempts')
        ->where('id', $attempt->getKey())
        ->update([
            'workflow' => 'legacy_copy',
            'admin_created_at' => null,
            'data_copied_at' => now(),
        ]);
    $attempt = $attempt->fresh();
    $copy = new TenantDataCopy;
    $copy->forceFill([
        'tenant_id' => (string) $tenant->getTenantKey(),
        'run_uuid' => (string) $attempt->getKey(),
        'provisioning_attempt_id' => (string) $attempt->getKey(),
        'run_generation' => (int) $attempt->run_generation,
        'target_database' => $database,
        'schema_version' => $schemaVersion,
        'source_admin_user_id' => (int) $admin->getKey(),
        'verified_credential_generation' => (int) $credential->credential_generation,
        'status' => 'completed',
        'source_counts' => $counts,
        'target_counts' => $counts,
        'source_checksums' => $checksums,
        'target_checksums' => $checksums,
        'verified_at' => now(),
        'completed_at' => now(),
    ]);
    $copy->save();

    $evidence = [
        'evidence_version' => 1,
        'workflow' => [
            'tenant_id' => (string) $tenant->getTenantKey(),
            'attempt_id' => (string) $attempt->getKey(),
            'run_generation' => (int) $attempt->run_generation,
            'credential_generation' => (int) $credential->credential_generation,
            'credential_attempt_id' => (string) $attempt->getKey(),
            'credential_run_generation' => (int) $attempt->run_generation,
            'target_database' => $database,
            'schema_version' => $schemaVersion,
            'domain_present' => true,
        ],
        'marker' => [
            'tenant_id' => (string) $tenant->getTenantKey(),
            'database_name' => $database,
            'owner_type' => 'legacy_copy',
            'owner_token' => (string) $attempt->getKey(),
        ],
        'runtime' => [
            'selected_database' => $database,
            'account_key_checksum' => hash('sha256', (string) $credential->runtime_account_key),
            'dml_allowed' => true,
            'ddl_denied' => true,
            'central_denied' => true,
            'exact_dml_grant' => true,
        ],
        'administrator' => [
            'id' => (int) $admin->getKey(),
            'password_hash_checksum' => hash('sha256', (string) $attempt->admin_password_hash),
        ],
        'migrations' => ['checksum' => $migrationEvidence['checksum']],
        'data' => [
            'evidence_version' => 1,
            'schema_fingerprint' => $migrationEvidence['schema_fingerprint'],
            'source_counts' => $counts,
            'target_counts' => $counts,
            'source_checksums' => $checksums,
            'target_checksums' => $checksums,
            'source_decimal_aggregates' => [],
            'target_decimal_aggregates' => [],
            'source_password_evidence' => [],
            'target_password_evidence' => [],
            'target_foreign_keys' => ['synthetic' => true],
            'auto_increment' => [
                'probes' => [
                    'categories' => ['pre_probe_next_id' => 1, 'assigned_id' => 1, 'restored_next_id' => 1],
                    'customers' => ['pre_probe_next_id' => 1, 'assigned_id' => 1, 'restored_next_id' => 1],
                ],
                'source_minimums' => ['users' => 1],
                'target' => ['users' => ['maximum_id' => 1, 'next_id' => 2]],
            ],
        ],
    ];
    $record = app(CutoverEvidenceAuthenticator::class)->record($tenant, $attempt, $evidence);
    $copy->forceFill(['cutover_evidence_id' => (string) $record->getKey()])->save();

    return [$tenant, $copy->fresh(), $record];
}

function retiredCopyCleanup(string $tenantId): void
{
    DestructiveTenantTestGuard::assertSafe();
    if (preg_match('/\Alegacy_compat_[a-z0-9]{8}\z/D', $tenantId) !== 1) {
        throw new RuntimeException('Synthetic legacy compatibility cleanup refused an unexpected tenant.');
    }

    // Only this test's synthetic records bypass model immutability before Pest removes the tenant.
    $central = DB::connection('central');
    $central->table('tenant_data_copies')->where('tenant_id', $tenantId)
        ->update(['cutover_evidence_id' => null]);
    $central->table('tenant_data_copies')->where('tenant_id', $tenantId)->delete();
    $central->table('tenant_cutover_evidences')->where('tenant_id', $tenantId)->delete();
}
