<?php

declare(strict_types=1);

namespace App\Actions\Tenancy;

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Enums\ProvisioningWorkflow;
use App\Exceptions\TenantProvisioningException;
use App\Jobs\ProvisionTenant;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Support\Auth\AdministratorEmailConfirmation;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class StartTenantProvisioning
{
    public function start(Tenant $tenant, string $desiredStatus, string $adminPasswordHash): TenantProvisioningAttempt
    {
        $this->assertInput($desiredStatus, $adminPasswordHash);

        try {
            return DB::connection('central')->transaction(function () use ($tenant, $desiredStatus, $adminPasswordHash): TenantProvisioningAttempt {
                $lockedTenant = Tenant::query()->whereKey($tenant->getTenantKey())->lockForUpdate()->firstOrFail();
                if (UpdateAdministratorEmail::pendingContext($lockedTenant) !== null || AdministratorEmailConfirmation::context($lockedTenant) !== null) {
                    throw new DomainException('Complete the pending administrator email change before provisioning.');
                }
                $currentAttempt = $lockedTenant->currentProvisioningAttempt()->lockForUpdate()->first();

                if ($currentAttempt === null) {
                    $attemptNumber = ((int) $lockedTenant->provisioningAttempts()->max('attempt_number')) + 1;
                    $attempt = TenantProvisioningAttempt::startForTenant(
                        $lockedTenant,
                        $attemptNumber,
                        $desiredStatus,
                        $adminPasswordHash,
                        ProvisioningWorkflow::Provisioning,
                    );
                    $lockedTenant->forceFill(['current_provisioning_attempt_id' => $attempt->getKey()]);
                } else {
                    $attempt = $this->restartFailedAttempt($currentAttempt, $desiredStatus, $adminPasswordHash);
                }

                $lockedTenant->forceFill([
                    'status' => 'pending',
                    'requested_status' => $desiredStatus,
                    'provisioning_error' => null,
                    'provisioning_failed_at' => null,
                    'provisioned_at' => null,
                ])->save();

                // The database queue uses the same central connection. Forcing
                // this insert before commit makes the attempt and job atomic:
                // either both commit, or a queue write failure rolls both back.
                ProvisionTenant::dispatch(
                    (string) $attempt->getKey(),
                    (int) $attempt->run_generation,
                )->beforeCommit();

                return $attempt->fresh();
            });
        } catch (DomainException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->logDispatchFailure(
                (string) $tenant->getTenantKey(),
                $exception,
            );

            throw new TenantProvisioningException(ProvisioningErrorCode::UnexpectedFailure);
        }
    }

    private function restartFailedAttempt(
        TenantProvisioningAttempt $attempt,
        string $desiredStatus,
        string $adminPasswordHash,
    ): TenantProvisioningAttempt {
        if ($attempt->workflow !== ProvisioningWorkflow::Provisioning) {
            throw new DomainException('Legacy copy attempts cannot be restarted as provisioning attempts.');
        }

        if ($attempt->state !== ProvisioningAttemptState::Failed) {
            throw new DomainException('Only a failed provisioning attempt can be repaired.');
        }

        $replaySchemaAndAccess = in_array($attempt->stage, [
            ProvisioningStage::Migrated,
            ProvisioningStage::RuntimeGranted,
            ProvisioningStage::AdminCreated,
            ProvisioningStage::Verified,
        ], true);

        $values = [
            'run_generation' => (int) $attempt->run_generation + 1,
            'state' => ProvisioningAttemptState::Pending,
            'desired_status' => $desiredStatus,
            'admin_password_hash' => $adminPasswordHash,
            'error_code' => null,
            'failed_at' => null,
            'completed_at' => null,
        ];

        if ($replaySchemaAndAccess) {
            $values = [
                ...$values,
                'stage' => ProvisioningStage::DatabaseCreated,
                'migrated_at' => null,
                'runtime_granted_at' => null,
                'admin_created_at' => null,
                'verified_at' => null,
            ];
        }

        $attempt->forceFill($values)->save();

        return $attempt;
    }

    private function assertInput(string $desiredStatus, string $adminPasswordHash): void
    {
        if (! in_array($desiredStatus, ['active', 'inactive'], true)
            || (password_get_info($adminPasswordHash)['algoName'] ?? 'unknown') === 'unknown'
        ) {
            throw new DomainException('Provisioning input is invalid.');
        }
    }

    private function logDispatchFailure(string $tenantId, Throwable $exception): void
    {
        $context = [
            'tenant_id' => $tenantId,
            'error_code' => ProvisioningErrorCode::UnexpectedFailure->value,
            'exception_type' => $exception::class,
        ];

        if ($exception instanceof QueryException) {
            $context['sql_state'] = (string) ($exception->errorInfo[0] ?? '');
            $context['driver_code'] = (int) ($exception->errorInfo[1] ?? 0);
        }

        try {
            Log::error('Tenant provisioning enqueue failed.', $context);
        } catch (Throwable) {
            // A logging outage must not expose the original queue exception.
        }
    }
}
