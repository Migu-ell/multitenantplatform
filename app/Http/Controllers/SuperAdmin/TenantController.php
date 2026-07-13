<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Hash;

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
            'shop_name'        => 'required|string|max:100',
            'business_address' => 'nullable|string|max:255',
            'owner_name'       => 'required|string|max:100',
            'email'            => 'required|email|unique:tenants,email|unique:users,email',
            'phone_number'     => 'nullable|string|max:20',
            'username'         => 'nullable|string|max:50',
            'password'         => 'required|string|min:8',
            'status'           => 'required|in:active,inactive',
        ]);

        $tenant = Tenant::create([
            'id'           => Str::slug($validated['shop_name']) . '-' . Str::random(4),
            'shop_name'    => $validated['shop_name'],
            'owner_name'   => $validated['owner_name'],
            'email'        => $validated['email'],
            'phone_number' => $validated['phone_number'] ?? null,
            'status'       => $validated['status'],
            'data'         => [
                'business_address' => $validated['business_address'] ?? null,
                'username'         => $validated['username'] ?? null,
            ],
        ]);

        $tenant->domains()->create([
            'domain' => Str::slug($validated['shop_name']) . '.' . config('app.central_domain', 'localhost'),
        ]);

        User::create([
            'tenant_id' => $tenant->id,
            'name'      => $validated['owner_name'],
            'email'     => $validated['email'],
            'password'  => bcrypt($validated['password']),
            'role'      => 'shop_admin',
            'is_active' => true,
        ]);

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant created successfully.');
    }

    public function show(Tenant $tenant)
    {
        $tenant->load('domains');
        $staff = User::where('tenant_id', $tenant->id)->get();
        return view('super-admin.tenants.show', compact('tenant', 'staff'));
    }

    public function edit(Tenant $tenant)
    {
        return view('super-admin.tenants.edit', compact('tenant'));
    }

    public function update(Request $request, Tenant $tenant)
    {
        $validated = $request->validate([
            'shop_name'        => 'required|string|max:100',
            'business_address' => 'nullable|string|max:255',
            'owner_name'       => 'required|string|max:100',
            'phone_number'     => 'nullable|string|max:20',
            'username'         => 'nullable|string|max:50',
            'status'           => 'required|in:active,inactive',
        ]);

        $tenant->update([
            'shop_name'    => $validated['shop_name'],
            'owner_name'   => $validated['owner_name'],
            'phone_number' => $validated['phone_number'] ?? null,
            'status'       => $validated['status'],
            'data'         => array_merge($tenant->data ?? [], [
                'business_address' => $validated['business_address'] ?? null,
                'username'         => $validated['username'] ?? null,
            ]),
        ]);

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant updated successfully.');
    }

    public function destroy(Tenant $tenant)
    {
        User::where('tenant_id', $tenant->id)->delete();
        $tenant->delete();
        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant deleted successfully.');
    }

    public function repair(Request $request, Tenant $tenant)
    {
        $user = User::where('email', $tenant->email)->first();

        if ($user) {
            $updates = [];

            if ($user->tenant_id !== $tenant->id) {
                $updates['tenant_id'] = $tenant->id;
            }

            if ($user->role !== 'shop_admin') {
                $updates['role'] = 'shop_admin';
            }

            if (! $user->is_active) {
                $updates['is_active'] = true;
            }

            if (! empty($updates)) {
                $user->update($updates);
                return redirect()->route('admin.tenants.index')
                    ->with('success', 'Tenant admin repaired successfully.');
            }

            return redirect()->route('admin.tenants.index')
                ->with('success', 'Tenant admin is already valid.');
        }

        $validated = $request->validate([
            'admin_password' => 'required|string|min:8',
        ]);

        User::create([
            'tenant_id' => $tenant->id,
            'name'      => $tenant->owner_name,
            'email'     => $tenant->email,
            'password'  => Hash::make($validated['admin_password']),
            'role'      => 'shop_admin',
            'is_active' => true,
        ]);

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant admin created successfully.');
    }
}
