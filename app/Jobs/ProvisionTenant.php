<?php

namespace App\Jobs;

use App\Actions\Tenancy\ProvisionTenant as ProvisionTenantAction;
use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

class ProvisionTenant implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 900;

    public int $uniqueFor = 3600;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $adminPasswordHash,
    ) {
        $this->onQueue('provisioning');
    }

    public function uniqueId(): string
    {
        return 'tenant:'.$this->tenantId;
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->uniqueId()))
                ->releaseAfter(60)
                ->expireAfter($this->timeout + 60),
        ];
    }

    public function handle(ProvisionTenantAction $provisionTenant): void
    {
        $tenant = Tenant::query()->find($this->tenantId);

        if ($tenant === null) {
            return;
        }

        if (in_array($tenant->status, ['active', 'inactive'], true) && $tenant->provisioned_at !== null) {
            return;
        }

        $tenant->forceFill([
            'status' => 'provisioning',
            'provisioning_error' => null,
            'provisioning_failed_at' => null,
        ])->save();

        $provisionTenant->provision($tenant, $this->adminPasswordHash);
    }

    public function failed(?Throwable $exception): void
    {
        $tenant = Tenant::query()->find($this->tenantId);

        if ($tenant === null) {
            return;
        }

        // A stale terminal callback must not downgrade a tenant completed by a
        // later operator repair attempt.
        if (in_array($tenant->status, ['active', 'inactive'], true) && $tenant->provisioned_at !== null) {
            return;
        }

        $tenant->forceFill([
            'status' => 'failed',
            'provisioning_error' => Str::limit($exception?->getMessage() ?? 'Provisioning failed.', 500),
            'provisioning_failed_at' => now()->toISOString(),
        ])->save();
    }
}
