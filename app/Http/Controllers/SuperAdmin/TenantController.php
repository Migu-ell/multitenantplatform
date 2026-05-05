<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TenantController extends Controller
{
    public function index()
    {
        $tenants = Tenant::latest()->paginate(10);
        return view('super-admin.tenants.index', compact('tenants'));
    }

    public function create()
    {
        return view('super-admin.tenants.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'shop_name'    => 'required|string|max:100',
            'owner_name'   => 'required|string|max:100',
            'email'        => 'required|email|unique:tenants,email',
            'phone_number' => 'nullable|string|max:20',
            'domain'       => 'required|string|unique:domains,domain',
            'admin_password' => 'required|string|min:8',
        ]);

        // Create tenant
        $tenant = Tenant::create([
            'id'           => Str::slug($validated['shop_name']) . '-' . Str::random(4),
            'shop_name'    => $validated['shop_name'],
            'owner_name'   => $validated['owner_name'],
            'email'        => $validated['email'],
            'phone_number' => $validated['phone_number'] ?? null,
            'status'       => 'active',
        ]);

        // Create domain
        $tenant->domains()->create([
            'domain' => $validated['domain'],
        ]);

        // Create shop admin user for this tenant
        User::create([
            'tenant_id' => $tenant->id,
            'name'      => $validated['owner_name'],
            'email'     => $validated['email'],
            'password'  => bcrypt($validated['admin_password']),
            'role'      => 'shop_admin',
            'is_active' => true,
        ]);

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant created successfully.');
    }

    public function show(Tenant $tenant)
    {
        $tenant->load('domains');
        $users = User::where('tenant_id', $tenant->id)->get();
        return view('super-admin.tenants.show', compact('tenant', 'users'));
    }

    public function edit(Tenant $tenant)
    {
        return view('super-admin.tenants.edit', compact('tenant'));
    }

    public function update(Request $request, Tenant $tenant)
    {
        $validated = $request->validate([
            'shop_name'    => 'required|string|max:100',
            'owner_name'   => 'required|string|max:100',
            'phone_number' => 'nullable|string|max:20',
            'status'       => 'required|in:active,inactive',
        ]);

        $tenant->update($validated);

        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant updated successfully.');
    }

    public function destroy(Tenant $tenant)
    {
        $tenant->delete();
        return redirect()->route('admin.tenants.index')
            ->with('success', 'Tenant deleted successfully.');
    }
}