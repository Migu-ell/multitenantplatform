<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Models\TenantSchemaDeployment;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class TenantSchemaDeploymentRecorder
{
    public function __construct(private readonly TenantMigrationRunner $migrationRunner) {}

    public function record(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
    ): TenantSchemaDeployment {
        $migrationEvidence = $this->migrationRunner->verify($tenant);
        $digest = (string) ($migrationEvidence['checksum'] ?? '');
        $fingerprint = (string) ($migrationEvidence['schema_fingerprint'] ?? '');
        if (! $this->isDigest($digest) || ! $this->isDigest($fingerprint)) {
            throw new RuntimeException('Tenant schema deployment evidence is invalid.');
        }

        return DB::connection('central')->transaction(function () use (
            $tenant,
            $attempt,
            $digest,
            $fingerprint,
        ): TenantSchemaDeployment {
            $lockedTenant = Tenant::query()->whereKey($tenant->getTenantKey())->lockForUpdate()->first();
            $lockedAttempt = TenantProvisioningAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedTenant === null
                || $lockedAttempt === null
                || ! hash_equals(
                    (string) $lockedTenant->current_provisioning_attempt_id,
                    (string) $lockedAttempt->getKey(),
                )
                || (int) $lockedAttempt->run_generation !== (int) $attempt->run_generation
            ) {
                throw new RuntimeException('Tenant schema deployment lifecycle is stale.');
            }

            $deployment = TenantSchemaDeployment::query()
                ->whereKey($tenant->getTenantKey())
                ->lockForUpdate()
                ->first() ?? new TenantSchemaDeployment;
            $deployment->forceFill([
                'tenant_id' => (string) $tenant->getTenantKey(),
                'provisioning_attempt_id' => (string) $attempt->getKey(),
                'run_generation' => (int) $attempt->run_generation,
                'migration_content_digest' => $digest,
                'schema_fingerprint' => $fingerprint,
                'verified_at' => now(),
            ])->save();

            return $deployment->fresh();
        });
    }

    public function isCurrent(Tenant $tenant, TenantProvisioningAttempt $attempt): bool
    {
        $deployment = TenantSchemaDeployment::query()->find($tenant->getTenantKey());
        $expected = $this->migrationRunner->expectedEvidence();

        return $deployment instanceof TenantSchemaDeployment
            && hash_equals(
                (string) $attempt->getKey(),
                (string) $deployment->provisioning_attempt_id,
            )
            && (int) $attempt->run_generation === (int) $deployment->run_generation
            && hash_equals(
                (string) $expected['checksum'],
                (string) $deployment->migration_content_digest,
            )
            && $this->isDigest((string) $deployment->schema_fingerprint)
            && $deployment->verified_at !== null
            && $tenant->domains()->exists();
    }

    private function isDigest(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }
}
