<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\GrantTenantStorageRequest;
use App\Http\Requests\SuperAdmin\UpdateTenantStorageRequest;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TenantStorageGrantController extends Controller
{
    public function update(UpdateTenantStorageRequest $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validated();
        $message = DB::connection('central')->transaction(function () use ($request, $tenant, $data): string {
            $shop = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            if ($shop->storageGrants()->where('request_id', $data['request_id'])->exists()) {
                return 'This storage adjustment was already processed.';
            }

            $extra = $shop->extraStorageGigabytes();
            if ($extra !== (int) $data['expected_extra_gb'] || $shop->effectiveSubscriptionTier()->value !== $data['expected_tier']) {
                throw ValidationException::withMessages(['storage_allowance' => 'The tier or storage changed. Review the updated allowance before saving.']);
            }

            $plan = $shop->effectiveSubscriptionTier()->databaseAllowanceBytes() / 1_000_000_000;
            $target = (float) $data['total_gb'] - $plan;
            if ($target < 0 || floor($target) !== $target) {
                throw ValidationException::withMessages(['total_gb' => "Start at the plan allowance of {$plan} GB and add whole GB."]);
            }
            $delta = (int) $target - $extra;
            if ($delta === 0) {
                return 'The allowance already matches that total.';
            }
            $shop->storageGrants()->create([
                'request_id' => $data['request_id'], 'granted_by' => $request->user('central')->getKey(),
                'delta_gigabytes' => $delta,
            ]);

            return 'Storage allowance updated.';
        });

        return redirect()->route('admin.tenants.show', $tenant)->with('storage_grant_message', $message);
    }

    public function __invoke(GrantTenantStorageRequest $request, Tenant $tenant): RedirectResponse
    {
        $created = DB::connection('central')->transaction(function () use ($request, $tenant): bool {
            $shop = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());

            return $shop->storageGrants()->firstOrCreate(
                ['request_id' => $request->validated('request_id')],
                ['granted_by' => $request->user('central')->getKey()],
            )->wasRecentlyCreated;
        });

        return redirect()->route('admin.tenants.show', $tenant)->with('storage_grant_message',
            $created ? 'Added 1 GB of extra storage.' : 'This 1 GB increase was already recorded.');
    }
}
