<?php

declare(strict_types=1);

namespace App\Http\Controllers\SuperAdmin;

use App\Enums\ProvisioningAttemptState;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class ProvisioningSnapshotController extends Controller
{
    private const MAX_TENANTS_PER_REQUEST = 50;

    public function __invoke(Request $request): JsonResponse
    {
        $tenantIds = $this->validatedTenantIds($request);
        $tenants = $this->tenantsById($tenantIds);

        return response()
            ->json([
                'data' => $tenantIds
                    ->map(function (string $tenantId) use ($tenants): ?array {
                        $tenant = $tenants->get($tenantId);

                        return $tenant instanceof Tenant ? $this->snapshot($tenant) : null;
                    })
                    ->filter()
                    ->values(),
                'meta' => [
                    'requested_count' => $tenantIds->count(),
                    'returned_count' => $tenants->count(),
                    'snapshot_at' => now()->toISOString(),
                ],
            ])
            ->withHeaders([
                'Cache-Control' => 'private, no-store, max-age=0',
                'Pragma' => 'no-cache',
            ]);
    }

    /**
     * @return Collection<int, string>
     */
    private function validatedTenantIds(Request $request): Collection
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_TENANTS_PER_REQUEST],
            'ids.*' => [
                'bail',
                'required',
                'string',
                'distinct:strict',
                'max:64',
                'regex:/\A[a-z0-9][a-z0-9_-]*\z/D',
            ],
        ]);

        return collect($validated['ids'])
            ->map(fn (mixed $tenantId): string => (string) $tenantId)
            ->values();
    }

    /**
     * @param  Collection<int, string>  $tenantIds
     * @return Collection<string, Tenant>
     */
    private function tenantsById(Collection $tenantIds): Collection
    {
        return Tenant::query()
            ->select([
                'id',
                'status',
                'requested_status',
                'current_provisioning_attempt_id',
                'updated_at',
            ])
            ->with([
                'currentProvisioningAttempt:id,state,stage,error_code,created_at,updated_at,completed_at,failed_at',
            ])
            ->whereIn('id', $tenantIds)
            ->get()
            ->keyBy(fn (Tenant $tenant): string => (string) $tenant->getTenantKey());
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Tenant $tenant): array
    {
        $attempt = $tenant->currentProvisioningAttempt;
        $errorCode = $attempt?->error_code;

        return [
            'id' => (string) $tenant->getTenantKey(),
            'status' => (string) $tenant->status,
            'requested_status' => $tenant->requested_status === null
                ? null
                : (string) $tenant->requested_status,
            'attempt_state' => $attempt?->state?->value,
            'current_stage' => $attempt?->stage?->value,
            'error' => $errorCode === null ? null : [
                'code' => $errorCode->value,
                'message' => $errorCode->safeMessage(),
            ],
            'terminal' => $this->isTerminal($tenant),
            'timestamps' => [
                'tenant_updated_at' => $tenant->updated_at?->toISOString(),
                'attempt_started_at' => $attempt?->created_at?->toISOString(),
                'attempt_updated_at' => $attempt?->updated_at?->toISOString(),
                'completed_at' => $attempt?->completed_at?->toISOString(),
                'failed_at' => $attempt?->failed_at?->toISOString(),
            ],
        ];
    }

    private function isTerminal(Tenant $tenant): bool
    {
        $attemptState = $tenant->currentProvisioningAttempt?->state;

        if ($attemptState !== null) {
            return in_array($attemptState, [
                ProvisioningAttemptState::Succeeded,
                ProvisioningAttemptState::Failed,
            ], true);
        }

        return in_array($tenant->status, ['active', 'inactive', 'failed'], true);
    }
}
