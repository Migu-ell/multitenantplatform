<?php

declare(strict_types=1);

namespace App\Actions\Tenancy;

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Models\TenantProvisioningAttempt;
use App\Models\TenantSchemaDeployment;
use App\Services\Tenancy\TenantSchemaDeploymentRecorder;
use App\Tenancy\MySqlTenantProvisioningLock;
use App\Tenancy\TenantMigrationRunner;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DeployTenantSchema
{
    public function __construct(
        private readonly MySqlTenantProvisioningLock $provisioningLock,
        private readonly TenantMigrationRunner $migrationRunner,
        private readonly TenantSchemaDeploymentRecorder $schemaDeployments,
    ) {}

    public function deploy(Tenant $tenant): TenantSchemaDeployment
    {
        return $this->provisioningLock->withGlobalLock(
            fn (): TenantSchemaDeployment => $this->deployWhileGlobalLockHeld($tenant),
        );
    }

    public function deployWhileGlobalLockHeld(Tenant $tenant): TenantSchemaDeployment
    {
        try {
            return $this->provisioningLock->withTenantLockWhileGlobalHeld(
                $tenant,
                function () use ($tenant): TenantSchemaDeployment {
                    $attempt = $this->currentCompletedAttempt($tenant);

                    $this->migrationRunner->migrate($tenant);
                    $this->provisioningLock->assertOwned($tenant);

                    $this->migrationRunner->verify($tenant);
                    $this->provisioningLock->assertOwned($tenant);

                    $deployment = $this->schemaDeployments->record($tenant, $attempt);
                    $this->provisioningLock->assertOwned($tenant);

                    return $deployment;
                },
            );
        } catch (TenantProvisioningException $exception) {
            $this->logFailure($tenant, $exception->errorCode, $exception);

            throw new TenantProvisioningException($exception->errorCode);
        } catch (Throwable $exception) {
            $errorCode = ProvisioningErrorCode::VerificationFailed;
            $this->logFailure($tenant, $errorCode, $exception);

            throw new TenantProvisioningException($errorCode);
        }
    }

    private function currentCompletedAttempt(Tenant $tenant): TenantProvisioningAttempt
    {
        $freshTenant = Tenant::query()
            ->whereKey($tenant->getTenantKey())
            ->first();
        $attempt = $freshTenant?->currentProvisioningAttempt()->first();

        if (! $freshTenant instanceof Tenant
            || ! $attempt instanceof TenantProvisioningAttempt
            || $attempt->state !== ProvisioningAttemptState::Succeeded
            || $attempt->stage !== ProvisioningStage::Verified
            || $attempt->error_code !== null
            || $attempt->verified_at === null
            || $attempt->completed_at === null
            || $freshTenant->provisioned_at === null
            || ! hash_equals(
                (string) $freshTenant->current_provisioning_attempt_id,
                (string) $attempt->getKey(),
            )
        ) {
            throw new TenantProvisioningException(
                ProvisioningErrorCode::AttemptConflict,
            );
        }

        return $attempt;
    }

    private function logFailure(
        Tenant $tenant,
        ProvisioningErrorCode $errorCode,
        Throwable $exception,
    ): void {
        try {
            Log::warning('Tenant schema deployment failed.', [
                'tenant_id' => (string) $tenant->getTenantKey(),
                'error_code' => $errorCode->value,
                'exception_type' => $exception::class,
            ]);
        } catch (Throwable) {
            // Logging must not replace the sanitized operator-facing failure.
        }
    }
}
