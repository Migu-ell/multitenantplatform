<?php

declare(strict_types=1);

namespace App\Actions\Tenancy;

use App\Enums\ProvisioningAttemptState;
use App\Enums\TenantDomainAccessState;
use App\Models\Tenant;
use App\ValueObjects\TenantDomainAccess;
use Illuminate\Database\Eloquent\Builder;

final class ResolveTenantDomainAccess
{
    public function __construct(
        private readonly AssessTenantRuntimeReadiness $runtimeReadiness,
    ) {}

    public function resolve(string $host): TenantDomainAccess
    {
        if (! $this->isValidHost($host)) {
            return new TenantDomainAccess(TenantDomainAccessState::Unknown);
        }

        $tenant = Tenant::query()
            ->with([
                'currentProvisioningAttempt',
                'runtimeDatabaseCredential',
            ])
            ->whereHas('domains', function (Builder $query) use ($host): void {
                $query->where('domain', $host);
            })
            ->first();

        if (! $tenant instanceof Tenant) {
            return new TenantDomainAccess(TenantDomainAccessState::Unknown);
        }

        if ($tenant->status === 'inactive') {
            return new TenantDomainAccess(TenantDomainAccessState::Inactive, $tenant);
        }

        if ($this->runtimeReadiness->assess($tenant)) {
            return new TenantDomainAccess(TenantDomainAccessState::Ready, $tenant);
        }

        $attemptState = $tenant->currentProvisioningAttempt?->state;

        return new TenantDomainAccess(
            match (true) {
                $tenant->status === 'failed'
                    || $attemptState === ProvisioningAttemptState::Failed => TenantDomainAccessState::Failed,
                $tenant->status === 'provisioning'
                    || $attemptState === ProvisioningAttemptState::Running => TenantDomainAccessState::Provisioning,
                $tenant->status === 'pending'
                    || $attemptState === ProvisioningAttemptState::Pending => TenantDomainAccessState::Pending,
                default => TenantDomainAccessState::Unavailable,
            },
            $tenant,
        );
    }

    private function isValidHost(string $host): bool
    {
        if ($host === ''
            || mb_strlen($host) > 253
            || $host !== mb_strtolower($host)
            || str_contains($host, '..')
        ) {
            return false;
        }

        foreach (explode('.', $host) as $label) {
            if (mb_strlen($label) > 63
                || preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/D', $label) !== 1
            ) {
                return false;
            }
        }

        return true;
    }
}
