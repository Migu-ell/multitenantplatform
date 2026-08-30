<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Enums\ProvisioningWorkflow;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantDataCopy;
use App\Models\TenantProvisioningAttempt;
use Illuminate\Support\Facades\DB;

final class LegacyCopyState
{
    /** @return array{tenant: Tenant, attempt: TenantProvisioningAttempt, copy: TenantDataCopy}|null */
    public function claim(string $attemptId, int $runGeneration): ?array
    {
        return DB::connection('central')->transaction(function () use ($attemptId, $runGeneration): ?array {
            $lifecycle = $this->lockLifecycle($attemptId, $runGeneration);
            if ($lifecycle === null) {
                return null;
            }

            ['tenant' => $tenant, 'attempt' => $attempt, 'copy' => $copy] = $lifecycle;
            if ($attempt->state === ProvisioningAttemptState::Succeeded) {
                return null;
            }

            if ($attempt->state !== ProvisioningAttemptState::Pending) {
                throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
            }

            $values = [
                'state' => ProvisioningAttemptState::Running,
                'execution_count' => (int) $attempt->execution_count + 1,
                'claimed_at' => now(),
                'error_code' => null,
                'failed_at' => null,
            ];
            if ($attempt->stage === ProvisioningStage::Pending) {
                $values['stage'] = ProvisioningStage::Claimed;
            }

            $attempt->forceFill($values)->save();
            $copy->forceFill([
                'status' => 'running',
                'started_at' => $copy->started_at ?? now(),
                'failed_at' => null,
                'error' => null,
            ])->save();
            $tenant->forceFill([
                'status' => 'inactive',
                'provisioning_error' => null,
                'provisioning_failed_at' => null,
            ])->save();

            return [
                'tenant' => $tenant->fresh(),
                'attempt' => $attempt->fresh(),
                'copy' => $copy->fresh(),
            ];
        });
    }

    public function checkpoint(
        string $attemptId,
        int $runGeneration,
        ProvisioningStage $stage,
        array $copyValues = [],
        ?TenantDatabaseCredential $credential = null,
    ): TenantDataCopy {
        return DB::connection('central')->transaction(function () use (
            $attemptId,
            $runGeneration,
            $stage,
            $copyValues,
            $credential,
        ): TenantDataCopy {
            $lifecycle = $this->requireLockedLifecycle($attemptId, $runGeneration);
            $attempt = $lifecycle['attempt'];
            $copy = $lifecycle['copy'];
            $lockedCredential = $credential === null
                ? null
                : TenantDatabaseCredential::query()
                    ->whereKey($lifecycle['tenant']->getTenantKey())
                    ->lockForUpdate()
                    ->first();

            if ($credential !== null
                && ($lockedCredential === null
                    || ! hash_equals(
                        (string) $credential->issued_for_attempt_id,
                        (string) $lockedCredential->issued_for_attempt_id,
                    )
                    || (int) $credential->credential_generation !== (int) $lockedCredential->credential_generation
                    || ! hash_equals($attemptId, (string) $lockedCredential->issued_for_attempt_id)
                    || (int) $lockedCredential->issued_for_run_generation !== $runGeneration)
            ) {
                throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
            }

            if ($this->stageRank($attempt->stage) < $this->stageRank($stage)) {
                $attempt->forceFill([
                    'stage' => $stage,
                    $this->stageTimestamp($stage) => now(),
                ])->save();
            }

            if ($copyValues !== []) {
                $copy->forceFill($copyValues)->save();
            }

            return $copy->fresh();
        });
    }

    public function updateCopy(
        string $attemptId,
        int $runGeneration,
        array $values,
    ): TenantDataCopy {
        return DB::connection('central')->transaction(function () use (
            $attemptId,
            $runGeneration,
            $values,
        ): TenantDataCopy {
            $lifecycle = $this->requireLockedLifecycle($attemptId, $runGeneration);
            $lifecycle['copy']->forceFill($values)->save();

            return $lifecycle['copy']->fresh();
        });
    }

    /** @return array{tenant: Tenant, attempt: TenantProvisioningAttempt, copy: TenantDataCopy} */
    public function current(string $attemptId, int $runGeneration): array
    {
        $attempt = TenantProvisioningAttempt::query()->with('tenant')->whereKey($attemptId)->first();
        $copy = TenantDataCopy::query()->where('provisioning_attempt_id', $attemptId)->first();
        $tenant = $attempt?->tenant;

        if (! $this->matches($tenant, $attempt, $copy, $attemptId, $runGeneration)
            || $attempt->state !== ProvisioningAttemptState::Running
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
        }

        return ['tenant' => $tenant, 'attempt' => $attempt, 'copy' => $copy];
    }

    public function recordFailure(
        string $attemptId,
        int $runGeneration,
        ProvisioningErrorCode $errorCode,
    ): void {
        DB::connection('central')->transaction(function () use (
            $attemptId,
            $runGeneration,
            $errorCode,
        ): void {
            $lifecycle = $this->lockLifecycle($attemptId, $runGeneration);
            if ($lifecycle === null
                || $lifecycle['attempt']->state === ProvisioningAttemptState::Succeeded
            ) {
                return;
            }

            $failedAt = now();
            $lifecycle['attempt']->forceFill([
                'state' => ProvisioningAttemptState::Failed,
                'error_code' => $errorCode,
                'failed_at' => $failedAt,
            ])->save();
            $lifecycle['copy']->forceFill([
                'status' => 'failed',
                'failed_at' => $failedAt,
                'error' => $errorCode->safeMessage(),
            ])->save();
            $lifecycle['tenant']->forceFill([
                'status' => $lifecycle['tenant']->requested_status === 'inactive'
                    ? 'inactive'
                    : 'failed',
                'provisioning_error' => $errorCode->safeMessage(),
                'provisioning_failed_at' => $failedAt,
            ])->save();
        });
    }

    /** @return array{tenant: Tenant, attempt: TenantProvisioningAttempt, copy: TenantDataCopy} */
    private function requireLockedLifecycle(string $attemptId, int $runGeneration): array
    {
        $lifecycle = $this->lockLifecycle($attemptId, $runGeneration);

        if ($lifecycle === null
            || $lifecycle['attempt']->state !== ProvisioningAttemptState::Running
        ) {
            throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
        }

        return $lifecycle;
    }

    /** @return array{tenant: Tenant, attempt: TenantProvisioningAttempt, copy: TenantDataCopy}|null */
    private function lockLifecycle(string $attemptId, int $runGeneration): ?array
    {
        $tenantId = TenantProvisioningAttempt::query()->whereKey($attemptId)->value('tenant_id');
        if (! is_string($tenantId)) {
            return null;
        }

        $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->first();
        $attempt = TenantProvisioningAttempt::query()->whereKey($attemptId)->lockForUpdate()->first();
        $copy = TenantDataCopy::query()
            ->where('provisioning_attempt_id', $attemptId)
            ->lockForUpdate()
            ->first();

        if (! $this->matches($tenant, $attempt, $copy, $attemptId, $runGeneration)) {
            return null;
        }

        return compact('tenant', 'attempt', 'copy');
    }

    private function matches(
        ?Tenant $tenant,
        ?TenantProvisioningAttempt $attempt,
        ?TenantDataCopy $copy,
        string $attemptId,
        int $runGeneration,
    ): bool {
        return $tenant !== null
            && $attempt !== null
            && $copy !== null
            && $attempt->workflow === ProvisioningWorkflow::LegacyCopy
            && (string) $attempt->tenant_id === (string) $tenant->getTenantKey()
            && hash_equals($attemptId, (string) $attempt->getKey())
            && hash_equals($attemptId, (string) $tenant->current_provisioning_attempt_id)
            && hash_equals($attemptId, (string) $copy->provisioning_attempt_id)
            && hash_equals($attemptId, (string) $copy->run_uuid)
            && (int) $attempt->run_generation === $runGeneration
            && (int) $copy->run_generation === $runGeneration;
    }

    private function stageRank(ProvisioningStage $stage): int
    {
        return match ($stage) {
            ProvisioningStage::Pending => 0,
            ProvisioningStage::Claimed => 1,
            ProvisioningStage::DatabaseCreated => 2,
            ProvisioningStage::Migrated => 3,
            ProvisioningStage::RuntimeGranted => 4,
            ProvisioningStage::DataCopied => 5,
            ProvisioningStage::Verified => 6,
            ProvisioningStage::AdminCreated => throw new TenantProvisioningException(
                ProvisioningErrorCode::WorkflowMismatch,
            ),
        };
    }

    private function stageTimestamp(ProvisioningStage $stage): string
    {
        return match ($stage) {
            ProvisioningStage::Claimed => 'claimed_at',
            ProvisioningStage::DatabaseCreated => 'database_created_at',
            ProvisioningStage::Migrated => 'migrated_at',
            ProvisioningStage::RuntimeGranted => 'runtime_granted_at',
            ProvisioningStage::DataCopied => 'data_copied_at',
            ProvisioningStage::Verified => 'verified_at',
            ProvisioningStage::Pending,
            ProvisioningStage::AdminCreated => throw new TenantProvisioningException(
                ProvisioningErrorCode::WorkflowMismatch,
            ),
        };
    }
}
