<?php

declare(strict_types=1);

namespace App\Actions\Tenancy;

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Enums\ProvisioningWorkflow;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Models\TenantDataCopy;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\MySqlTenantIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StartLegacyTenantCopy
{
    /**
     * @param  array{counts: array<string, int>, checksums: array<string, string>}  $source
     * @param  array{id: int, password_hash: string}  $administrator
     * @return array{attempt: TenantProvisioningAttempt, copy: TenantDataCopy}
     */
    public function start(
        Tenant $tenant,
        array $source,
        array $administrator,
        string $manifestVersion,
        bool $resume,
        bool $force,
    ): array {
        return DB::connection('central')->transaction(function () use (
            $tenant,
            $source,
            $administrator,
            $manifestVersion,
            $resume,
            $force,
        ): array {
            $lockedTenant = Tenant::query()->whereKey($tenant->getTenantKey())->lockForUpdate()->firstOrFail();
            $copy = TenantDataCopy::query()
                ->where('tenant_id', $lockedTenant->getTenantKey())
                ->lockForUpdate()
                ->first();
            $attempt = $lockedTenant->currentProvisioningAttempt()->lockForUpdate()->first();

            if ($copy === null) {
                if ($resume || $attempt !== null) {
                    throw new TenantProvisioningException(ProvisioningErrorCode::WorkflowMismatch);
                }

                return $this->create(
                    $lockedTenant,
                    $source,
                    $administrator,
                    $manifestVersion,
                    $force,
                );
            }

            return $this->restart(
                $lockedTenant,
                $attempt,
                $copy,
                $source,
                $administrator,
                $manifestVersion,
                $resume,
                $force,
            );
        });
    }

    /** @return array{attempt: TenantProvisioningAttempt, copy: TenantDataCopy} */
    private function create(
        Tenant $tenant,
        array $source,
        array $administrator,
        string $manifestVersion,
        bool $force,
    ): array {
        $desiredStatus = $this->initialDesiredStatus($tenant);
        $attemptId = (string) Str::uuid();
        $attemptNumber = ((int) $tenant->provisioningAttempts()->max('attempt_number')) + 1;
        $attempt = TenantProvisioningAttempt::startForTenant(
            $tenant,
            $attemptNumber,
            $desiredStatus,
            $administrator['password_hash'],
            ProvisioningWorkflow::LegacyCopy,
            $attemptId,
        );
        $copy = new TenantDataCopy;
        $copy->forceFill([
            'tenant_id' => $tenant->getTenantKey(),
            'run_uuid' => $attemptId,
            'provisioning_attempt_id' => $attemptId,
            'run_generation' => 1,
            'target_database' => MySqlTenantIdentifier::databaseNameFor($tenant),
            'schema_version' => $manifestVersion,
            'source_admin_user_id' => $administrator['id'],
            'status' => 'pending',
            'attempt' => 1,
            'target_reset_required' => $force,
            'progress' => [],
            'source_counts' => $source['counts'],
            'source_checksums' => $source['checksums'],
        ])->save();

        $tenant->forceFill([
            'current_provisioning_attempt_id' => $attemptId,
            'status' => 'inactive',
            'requested_status' => $desiredStatus,
            'provisioning_error' => null,
            'provisioning_failed_at' => null,
            'provisioned_at' => null,
        ])->save();

        return ['attempt' => $attempt->fresh(), 'copy' => $copy->fresh()];
    }

    /** @return array{attempt: TenantProvisioningAttempt, copy: TenantDataCopy} */
    private function restart(
        Tenant $tenant,
        ?TenantProvisioningAttempt $attempt,
        TenantDataCopy $copy,
        array $source,
        array $administrator,
        string $manifestVersion,
        bool $resume,
        bool $force,
    ): array {
        $this->assertIdentity(
            $tenant,
            $attempt,
            $copy,
            $source,
            $administrator,
            $manifestVersion,
        );

        if ($attempt->state === ProvisioningAttemptState::Succeeded
            && $copy->status === 'completed'
            && ! $force
        ) {
            return ['attempt' => $attempt, 'copy' => $copy];
        }

        if ($attempt->state === ProvisioningAttemptState::Succeeded
            || $copy->status === 'completed'
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
        }

        if (! $resume && ! $force) {
            if ($attempt->state !== ProvisioningAttemptState::Pending) {
                throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
            }

            $tenant->forceFill(['status' => 'inactive'])->save();

            return ['attempt' => $attempt, 'copy' => $copy];
        }

        $generation = (int) $attempt->run_generation + 1;
        $attemptValues = [
            'run_generation' => $generation,
            'state' => ProvisioningAttemptState::Pending,
            'stage' => $this->restartStage($attempt->stage),
            'error_code' => null,
            'claimed_at' => null,
            'runtime_granted_at' => null,
            'data_copied_at' => null,
            'verified_at' => null,
            'failed_at' => null,
            'completed_at' => null,
        ];
        $copyValues = [
            'run_generation' => $generation,
            'attempt' => $generation,
            'status' => 'pending',
            'failed_at' => null,
            'completed_at' => null,
            'error' => null,
            'target_reset_required' => $force,
            'target_counts' => null,
            'target_checksums' => null,
            'verified_credential_generation' => null,
            'verified_at' => null,
        ];

        if ($force) {
            $copyValues = [
                ...$copyValues,
                'current_table' => null,
                'last_source_id' => null,
                'progress' => [],
            ];
        }

        $attempt->forceFill($attemptValues)->save();
        $copy->forceFill($copyValues)->save();
        $tenant->forceFill([
            'status' => 'inactive',
            'provisioning_error' => null,
            'provisioning_failed_at' => null,
            'provisioned_at' => null,
        ])->save();

        return ['attempt' => $attempt->fresh(), 'copy' => $copy->fresh()];
    }

    private function assertIdentity(
        Tenant $tenant,
        ?TenantProvisioningAttempt $attempt,
        TenantDataCopy $copy,
        array $source,
        array $administrator,
        string $manifestVersion,
    ): void {
        if ($attempt === null
            || $attempt->workflow !== ProvisioningWorkflow::LegacyCopy
            || ! hash_equals((string) $attempt->getKey(), (string) $copy->provisioning_attempt_id)
            || ! hash_equals((string) $attempt->getKey(), (string) $copy->run_uuid)
            || ! hash_equals((string) $attempt->getKey(), (string) $tenant->current_provisioning_attempt_id)
            || ! hash_equals(MySqlTenantIdentifier::databaseNameFor($tenant), (string) $copy->target_database)
            || ! hash_equals($manifestVersion, (string) $copy->schema_version)
            || (int) $copy->source_admin_user_id !== $administrator['id']
            || ! hash_equals((string) $attempt->admin_password_hash, $administrator['password_hash'])
            || ! $this->mapsAreIdentical($copy->source_counts, $source['counts'])
            || ! $this->mapsAreIdentical($copy->source_checksums, $source['checksums'])
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::SourceDrift);
        }
    }

    private function initialDesiredStatus(Tenant $tenant): string
    {
        if ($tenant->status === 'inactive'
            && $tenant->current_provisioning_attempt_id === null
            && $tenant->provisioned_at === null
        ) {
            return 'inactive';
        }

        return in_array($tenant->requested_status, ['active', 'inactive'], true)
            ? $tenant->requested_status
            : ($tenant->status === 'active' ? 'active' : 'inactive');
    }

    private function restartStage(ProvisioningStage $stage): ProvisioningStage
    {
        return match ($stage) {
            ProvisioningStage::Verified,
            ProvisioningStage::DataCopied,
            ProvisioningStage::RuntimeGranted => ProvisioningStage::Migrated,
            default => $stage,
        };
    }

    private function mapsAreIdentical(?array $left, array $right): bool
    {
        if ($left === null) {
            return false;
        }

        ksort($left, SORT_STRING);
        ksort($right, SORT_STRING);

        return $left === $right;
    }
}
