<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Actions\Tenancy\AssessTenantRuntimeReadiness;
use App\Actions\Tenancy\ReadTenantDatabaseUsage;
use App\Actions\Tenancy\ReadTenantStaff;
use App\Actions\Tenancy\StartTenantProvisioning;
use App\Actions\Tenancy\UpdateAdministratorEmail;
use App\Enums\ProvisioningAttemptState;
use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\StoreTenantRequest;
use App\Http\Requests\SuperAdmin\UpdateTenantRequest;
use App\Models\Tenant;
use App\Support\Auth\AdministratorEmailConfirmation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class TenantController extends Controller
{
    public function __construct(
        private readonly StartTenantProvisioning $startTenantProvisioning,
        private readonly AssessTenantRuntimeReadiness $runtimeReadiness,
        private readonly ReadTenantStaff $readTenantStaff,
    ) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'in:active,inactive,pending,provisioning,failed'],
            'sort' => ['nullable', 'in:newest,oldest,name_asc,name_desc,status'],
            'deleted' => ['nullable', 'boolean'],
        ]);
        $sort = $filters['sort'] ?? 'newest';

        $tenants = Tenant::with('domains')
            ->when($request->boolean('deleted'), fn ($query) => $query->onlyTrashed())
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters): void {
                $search = '%'.trim($filters['q']).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('shop_name', 'like', $search)->orWhere('owner_name', 'like', $search)
                        ->orWhere('email', 'like', $search)->orWhere('id', 'like', $search);
                });
            })
            ->when($request->status, fn ($query, $status) => $query->where('status', $status))
            ->when($sort === 'oldest', fn ($query) => $query->oldest())
            ->when($sort === 'name_asc', fn ($query) => $query->orderBy('shop_name'))
            ->when($sort === 'name_desc', fn ($query) => $query->orderByDesc('shop_name'))
            ->when($sort === 'status', fn ($query) => $query->orderBy('status')->latest())
            ->when(! in_array($sort, ['oldest', 'name_asc', 'name_desc', 'status'], true), fn ($query) => $query->latest())
            ->paginate(12)
            ->withQueryString();

        return view('super-admin.tenants.index', compact('tenants', 'sort'));
    }

    public function create()
    {
        return view('super-admin.tenants.create');
    }

    public function store(StoreTenantRequest $request)
    {
        $validated = $request->validated();

        $slug = Str::limit(Str::slug($validated['shop_name']) ?: 'tenant', 40, '');
        $tenantId = $slug.'-'.Str::lower(Str::random(12));

        // Hash before queue serialization: neither Redis nor failed_jobs may ever
        // contain the administrator's plaintext credential.
        $adminPasswordHash = Hash::make($validated['password']);

        DB::connection('central')->transaction(function () use ($validated, $tenantId, $adminPasswordHash): void {
            $tenant = Tenant::query()->create([
                'id' => $tenantId,
                'shop_name' => $validated['shop_name'],
                'owner_name' => $validated['owner_name'],
                'email' => $validated['email'],
                'phone_number' => $validated['phone_number'] ?? null,
                'status' => 'pending',
                'business_address' => $validated['business_address'] ?? null,
                'requested_status' => $validated['status'],
                'subscription_tier' => $validated['subscription_tier'],
            ]);

            $this->startTenantProvisioning->start($tenant, $validated['status'], $adminPasswordHash);
        });

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant provisioning was queued.');
    }

    public function show(Tenant $tenant, ReadTenantDatabaseUsage $databaseUsage)
    {
        $tenant->load('domains');
        $staff = collect();
        $tenantDatabaseAvailable = false;

        if (in_array($tenant->status, ['active', 'inactive'], true) && $this->runtimeReadiness->canActivate($tenant)) {
            try {
                $staff = $tenant->status === 'inactive'
                    ? $this->readTenantStaff->readInactive($tenant)
                    : $this->readTenantStaff->read($tenant);
                $tenantDatabaseAvailable = true;
            } catch (Throwable $exception) {
                try {
                    Log::warning('Tenant staff data could not be loaded.', [
                        'tenant_id' => (string) $tenant->getTenantKey(),
                        'exception_type' => $exception::class,
                    ]);
                } catch (Throwable) {
                    // Logging failure must not expose the database error.
                }
            }
        }

        $administratorEmailPending = UpdateAdministratorEmail::pendingContext($tenant);
        $administratorEmailConfirmationPending = AdministratorEmailConfirmation::context($tenant);
        $storageUsage = $databaseUsage->read($tenant);
        $extraGigabytes = $tenant->extraStorageGigabytes();

        return view('super-admin.tenants.show', compact(
            'tenant',
            'staff',
            'tenantDatabaseAvailable',
            'administratorEmailPending',
            'administratorEmailConfirmationPending',
            'storageUsage',
            'extraGigabytes',
        ));
    }

    public function edit(Tenant $tenant)
    {
        return view('super-admin.tenants.edit', compact('tenant'));
    }

    public function update(UpdateTenantRequest $request, Tenant $tenant)
    {
        $validated = $request->validated();

        if ($validated['status'] === 'active' && ! $tenant->isReadyForActivation()) {
            throw ValidationException::withMessages([
                'status' => 'Provisioning or a verified legacy data copy must complete before activation.',
            ]);
        }

        DB::connection('central')->transaction(function () use ($tenant, $validated): void {
            $lockedTenant = Tenant::query()->whereKey($tenant->getTenantKey())->lockForUpdate()->firstOrFail();
            $lockedTenant->fill([
                'shop_name' => $validated['shop_name'],
                'owner_name' => $validated['owner_name'],
                'phone_number' => $validated['phone_number'] ?? null,
                'business_address' => $validated['business_address'] ?? null,
            ]);
            $lockedTenant->forceFill(['requested_status' => $validated['status']]);
            if (array_key_exists('subscription_tier', $validated)) {
                $lockedTenant->subscription_tier = $validated['subscription_tier'];
            }

            $attempt = $lockedTenant->currentProvisioningAttempt()->lockForUpdate()->first();
            if ($attempt !== null && in_array($attempt->state, [
                ProvisioningAttemptState::Pending,
                ProvisioningAttemptState::Running,
            ], true)) {
                $attempt->forceFill(['desired_status' => $validated['status']])->save();
            }

            if ($validated['status'] === 'active') {
                $lockedTenant->save();
                $lockedTenant->activate();
            } else {
                $lockedTenant->forceFill(['status' => 'inactive'])->save();
            }
        });

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant updated successfully.');
    }

    public function destroy(Tenant $tenant)
    {
        // Database destruction is intentionally a separate, audited operation.
        // A resource DELETE only revokes access and retains tenant data.
        DB::connection('central')->transaction(function () use ($tenant): void {
            $lockedTenant = Tenant::query()->whereKey($tenant->getTenantKey())->lockForUpdate()->firstOrFail();
            $lockedTenant->forceFill([
                'status' => 'inactive',
                'requested_status' => 'inactive',
            ])->save();

            $attempt = $lockedTenant->currentProvisioningAttempt()->lockForUpdate()->first();
            if ($attempt !== null && in_array($attempt->state, [
                ProvisioningAttemptState::Pending,
                ProvisioningAttemptState::Running,
            ], true)) {
                $attempt->forceFill(['desired_status' => 'inactive'])->save();
            }
        });

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant deactivated. Its database was retained.');
    }

    public function activate(Tenant $tenant)
    {
        DB::connection('central')->transaction(function () use ($tenant): void {
            $lockedTenant = Tenant::query()->whereKey($tenant->getTenantKey())->lockForUpdate()->firstOrFail();
            if ($lockedTenant->status !== 'inactive') {
                throw ValidationException::withMessages(['tenant_activation' => 'Only inactive tenants can be activated.']);
            }

            $attempt = $lockedTenant->currentProvisioningAttempt()->lockForUpdate()->first();
            if ($attempt !== null && in_array($attempt->state, [
                ProvisioningAttemptState::Pending,
                ProvisioningAttemptState::Running,
            ], true)) {
                throw ValidationException::withMessages(['tenant_activation' => 'Wait for tenant setup to finish before activating this tenant.']);
            }

            if (! $lockedTenant->isReadyForActivation()) {
                throw ValidationException::withMessages(['tenant_activation' => 'Provisioning or a verified legacy data copy must complete before activation.']);
            }

            $lockedTenant->forceFill(['requested_status' => 'active'])->save();
            $lockedTenant->activate();
        });

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant activated.');
    }

    public function archive(Tenant $tenant)
    {
        DB::connection('central')->transaction(function () use ($tenant): void {
            $locked = Tenant::whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'inactive') {
                throw ValidationException::withMessages(['tenant_delete' => 'Only inactive tenants can be deleted. Deactivate the tenant first.']);
            }
            $attempt = $locked->currentProvisioningAttempt()->lockForUpdate()->first();
            if (in_array($locked->status, ['pending', 'provisioning'], true)
                || ($attempt && in_array($attempt->state, [ProvisioningAttemptState::Pending, ProvisioningAttemptState::Running], true))) {
                throw ValidationException::withMessages(['tenant_delete' => 'Wait for tenant setup to finish before deleting this tenant.']);
            }
            $locked->forceFill(['status' => 'inactive', 'requested_status' => 'inactive'])->save();
            $locked->delete();
        });

        return redirect()->route('admin.tenants.index')->with('success', 'Tenant deleted. Its records are retained; restore it from Deleted tenants.');
    }

    public function restore(Tenant $tenant)
    {
        abort_unless($tenant->trashed(), 404);
        DB::connection('central')->transaction(function () use ($tenant): void {
            $locked = Tenant::onlyTrashed()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
            $locked->forceFill(['status' => 'inactive', 'requested_status' => 'inactive']);
            $locked->restore();
        });

        return redirect()->route('admin.tenants.index')->with('success', 'Tenant restored as inactive. Review its details before activating it.');
    }

    public function repair(Request $request, Tenant $tenant)
    {
        $validated = $request->validate([
            'admin_password' => 'required|string|min:8|max:255',
        ]);

        $adminPasswordHash = Hash::make($validated['admin_password']);

        DB::connection('central')->transaction(function () use ($tenant, $adminPasswordHash): void {
            $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getTenantKey());
            $desiredStatus = in_array($lockedTenant->requested_status, ['active', 'inactive'], true)
                ? $lockedTenant->requested_status
                : 'inactive';

            $this->startTenantProvisioning->start($lockedTenant, $desiredStatus, $adminPasswordHash);
        });

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant repair was queued.');
    }
}
