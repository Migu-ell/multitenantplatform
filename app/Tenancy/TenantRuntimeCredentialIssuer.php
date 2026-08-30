<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningErrorCode;
use App\Enums\ProvisioningStage;
use App\Exceptions\TenantProvisioningException;
use App\Models\Tenant;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\MySqlTenantIdentifier;
use DomainException;
use Illuminate\Support\Facades\DB;

final class TenantRuntimeCredentialIssuer
{
    public function issueFor(
        Tenant $tenant,
        TenantProvisioningAttempt $attempt,
        bool $rotate = false,
    ): TenantDatabaseCredential {
        return DB::connection('central')->transaction(function () use (
            $tenant,
            $attempt,
            $rotate,
        ): TenantDatabaseCredential {
            $lockedTenant = Tenant::query()->whereKey($tenant->getTenantKey())->lockForUpdate()->first();
            $lockedAttempt = TenantProvisioningAttempt::query()->whereKey($attempt->getKey())->lockForUpdate()->first();

            if ($lockedTenant === null
                || $lockedAttempt === null
                || (string) $lockedAttempt->tenant_id !== (string) $lockedTenant->getTenantKey()
                || (string) $lockedTenant->current_provisioning_attempt_id !== (string) $lockedAttempt->getKey()
                || $lockedAttempt->state !== ProvisioningAttemptState::Running
                || ! in_array($lockedAttempt->stage, [
                    ProvisioningStage::Migrated,
                    ProvisioningStage::RuntimeGranted,
                    ProvisioningStage::AdminCreated,
                    ProvisioningStage::DataCopied,
                    ProvisioningStage::Verified,
                ], true)
            ) {
                throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
            }

            $existing = $lockedTenant->runtimeDatabaseCredential()->lockForUpdate()->first();
            if (! $rotate
                && $existing !== null
                && (string) $existing->issued_for_attempt_id === (string) $lockedAttempt->getKey()
                && (int) $existing->issued_for_run_generation === (int) $lockedAttempt->run_generation
            ) {
                return $existing;
            }

            if ($lockedTenant->status === 'active') {
                throw new TenantProvisioningException(ProvisioningErrorCode::AttemptConflict);
            }

            $runtimeAccountHost = $this->runtimeAccountHost();
            $credential = $existing ?? new TenantDatabaseCredential;
            $credential->forceFill([
                'tenant_id' => $lockedTenant->getTenantKey(),
                'canonical_database_name' => MySqlTenantIdentifier::databaseNameFor($lockedTenant),
                'runtime_account_key' => TenantDatabaseCredential::runtimeAccountKey(
                    (string) $lockedTenant->getTenantKey(),
                    $runtimeAccountHost,
                ),
                'runtime_account_host' => $runtimeAccountHost,
                'runtime_password' => $this->generatePassword(),
                'issued_for_attempt_id' => $lockedAttempt->getKey(),
                'issued_for_run_generation' => (int) $lockedAttempt->run_generation,
                'credential_generation' => $existing === null ? 1 : ((int) $existing->credential_generation + 1),
            ])->save();

            return $credential->fresh();
        });
    }

    private function runtimeAccountHost(): string
    {
        $host = config('tenancy.runtime_account_host');
        if (! is_string($host)) {
            throw new DomainException('Tenant runtime account host is invalid.');
        }

        TenantDatabaseCredential::assertRuntimeAccountHost($host);

        return $host;
    }

    private function generatePassword(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
