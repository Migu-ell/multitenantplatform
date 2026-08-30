<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Contracts\Tenancy\TenantRuntimeConnectionResolver;
use App\Enums\ProvisioningAttemptState;
use App\Enums\ProvisioningStage;
use App\Models\Tenant;
use App\Models\TenantDatabaseCredential;
use App\Models\TenantProvisioningAttempt;
use App\Support\Tenancy\MySqlTenantIdentifier;
use App\ValueObjects\TenantRuntimeCredentials;
use DomainException;

final class StoredTenantRuntimeConnectionResolver implements TenantRuntimeConnectionResolver
{
    public function __construct(
        private readonly AssessTenantRuntimeReadiness $runtimeReadiness,
    ) {}

    public function resolve(Tenant $tenant): TenantRuntimeCredentials
    {
        $currentTenant = Tenant::query()
            ->with([
                'currentProvisioningAttempt',
                'runtimeDatabaseCredential',
                'dataCopy',
            ])
            ->whereKey($tenant->getTenantKey())
            ->first();
        $credential = $currentTenant?->runtimeDatabaseCredential;

        if ($currentTenant === null
            || ! $credential instanceof TenantDatabaseCredential
            || ! $this->runtimeReadiness->assess($currentTenant)
        ) {
            throw new DomainException('Tenant runtime credentials are unavailable.');
        }

        $canonicalDatabase = MySqlTenantIdentifier::databaseNameFor($currentTenant);
        if (! hash_equals($canonicalDatabase, (string) $credential->canonical_database_name)) {
            throw new DomainException('Tenant runtime credential database is not canonical.');
        }

        MySqlTenantIdentifier::assertRuntimeUsername((string) $credential->runtime_username);
        TenantDatabaseCredential::assertRuntimeAccountHost((string) $credential->runtime_account_host);

        if ((string) $credential->issued_for_attempt_id === ''
            || (string) $credential->issued_for_attempt_id !== (string) $currentTenant->current_provisioning_attempt_id
        ) {
            throw new DomainException('Tenant runtime credential attempt is invalid.');
        }

        $attempt = TenantProvisioningAttempt::query()
            ->whereKey($credential->issued_for_attempt_id)
            ->where('tenant_id', $currentTenant->getTenantKey())
            ->first();

        if ($attempt === null
            || $attempt->state !== ProvisioningAttemptState::Succeeded
            || (int) $credential->issued_for_run_generation !== (int) $attempt->run_generation
            || $attempt->stage !== ProvisioningStage::Verified
        ) {
            throw new DomainException('Tenant runtime credentials are not ready.');
        }

        return new TenantRuntimeCredentials(
            (string) $credential->runtime_username,
            (string) $credential->runtime_password,
            (string) $credential->runtime_account_host,
        );
    }
}
