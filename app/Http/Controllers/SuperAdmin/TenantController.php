<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Jobs\ProvisionTenant as ProvisionTenantJob;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenantController extends Controller
{
    public function index(Request $request)
    {
        $sort = $request->input('sort', 'newest');

        $tenants = Tenant::with('domains')
            ->when($request->q, fn ($query, $q) => $query->where('shop_name', 'like', "%{$q}%"))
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

    public function store(Request $request)
    {
        $validated = $request->validate([
            'shop_name' => 'required|string|max:100|unique:central.tenants,shop_name',
            'business_address' => 'nullable|string|max:255',
            'owner_name' => 'required|string|max:100',
            'email' => 'required|email|max:255|unique:central.tenants,email',
            'phone_number' => 'nullable|string|max:20',
            'username' => 'nullable|string|max:50',
            'password' => 'required|string|min:8',
            'status' => 'required|in:active,inactive',
        ]);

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
                'username' => $validated['username'] ?? null,
                'requested_status' => $validated['status'],
            ]);

            $tenant->domains()->create([
                'domain' => $tenantId.'.'.config('app.central_domain', 'localhost'),
            ]);

            ProvisionTenantJob::dispatch((string) $tenant->getTenantKey(), $adminPasswordHash)
                ->afterCommit();
        });

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant provisioning was queued.');
    }

    public function show(Tenant $tenant)
    {
        $tenant->load('domains');
        $staff = $tenant->run(fn () => User::query()->orderBy('name')->get());

        return view('super-admin.tenants.show', compact('tenant', 'staff'));
    }

    public function edit(Tenant $tenant)
    {
        return view('super-admin.tenants.edit', compact('tenant'));
    }

    public function update(Request $request, Tenant $tenant)
    {
        $validated = $request->validate([
            'shop_name' => 'required|string|max:100',
            'business_address' => 'nullable|string|max:255',
            'owner_name' => 'required|string|max:100',
            'phone_number' => 'nullable|string|max:20',
            'username' => 'nullable|string|max:50',
            'status' => 'required|in:active,inactive',
        ]);

        if ($validated['status'] === 'active' && ! $tenant->isReadyForActivation()) {
            throw ValidationException::withMessages([
                'status' => 'Provisioning or a verified legacy data copy must complete before activation.',
            ]);
        }

        $tenant->fill([
            'shop_name' => $validated['shop_name'],
            'owner_name' => $validated['owner_name'],
            'phone_number' => $validated['phone_number'] ?? null,
            'business_address' => $validated['business_address'] ?? null,
            'username' => $validated['username'] ?? null,
        ])->save();

        if ($validated['status'] === 'active') {
            $tenant->activate();
        } else {
            $tenant->forceFill(['status' => 'inactive'])->save();
        }

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant updated successfully.');
    }

    public function destroy(Tenant $tenant)
    {
        // Database destruction is intentionally a separate, audited operation.
        // A resource DELETE only revokes access and retains tenant data.
        $tenant->update(['status' => 'inactive']);

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant deactivated. Its database was retained.');
    }

    public function repair(Request $request, Tenant $tenant)
    {
        $validated = $request->validate([
            'admin_password' => 'required|string|min:8|max:255',
        ]);

        $adminPasswordHash = Hash::make($validated['admin_password']);

        DB::connection('central')->transaction(function () use ($tenant, $adminPasswordHash): void {
            $lockedTenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->getTenantKey());

            $lockedTenant->forceFill([
                'status' => 'pending',
                'requested_status' => 'active',
                'provisioning_error' => null,
                'provisioning_failed_at' => null,
            ])->save();

            ProvisionTenantJob::dispatch((string) $lockedTenant->getTenantKey(), $adminPasswordHash)
                ->afterCommit();
        });

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant repair was queued.');
    }
}
