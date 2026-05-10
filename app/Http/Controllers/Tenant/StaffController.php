<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\RepairJob;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class StaffController extends Controller
{
    public function index()
    {
        $tenantId = tenant('id');

        $cashiers = User::where('tenant_id', $tenantId)
            ->where('role', 'cashier')
            ->orderBy('name')
            ->get();

        $technicians = User::where('tenant_id', $tenantId)
            ->where('role', 'technician')
            ->orderBy('name')
            ->get();

        $salesStats = Sale::where('tenant_id', $tenantId)
            ->selectRaw('cashier_id, COUNT(*) as total_sales, COALESCE(SUM(total_amount), 0) as total_amount')
            ->groupBy('cashier_id')
            ->get()
            ->keyBy('cashier_id');

        $repairStats = RepairJob::where('tenant_id', $tenantId)
            ->selectRaw("technician_id, SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as in_progress, SUM(CASE WHEN status IN ('completed', 'released') THEN 1 ELSE 0 END) as repaired")
            ->groupBy('technician_id')
            ->get()
            ->keyBy('technician_id');

        return view('app.staff.index', compact('cashiers', 'technicians', 'salesStats', 'repairStats'));
    }

    public function create()
    {
        return view('app.staff.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'required|email|max:150|unique:users,email',
            'role' => 'required|in:cashier,technician',
            'password' => 'required|string|min:8',
        ]);

        User::create([
            'tenant_id' => tenant('id'),
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => $validated['role'],
            'is_active' => true,
        ]);

        return redirect()->route('app.staff.index')
            ->with('success', 'Staff member created successfully.');
    }

    public function edit(string $id)
    {
        $member = User::where('tenant_id', tenant('id'))
            ->whereIn('role', ['cashier', 'technician'])
            ->findOrFail($id);

        return view('app.staff.edit', compact('member'));
    }

    public function update(Request $request, string $id)
    {
        $member = User::where('tenant_id', tenant('id'))
            ->whereIn('role', ['cashier', 'technician'])
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'required|email|max:150|unique:users,email,' . $member->id,
            'role' => 'required|in:cashier,technician',
            'password' => 'nullable|string|min:8',
        ]);

        $updates = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
        ];

        if (!empty($validated['password'])) {
            $updates['password'] = Hash::make($validated['password']);
        }

        $member->update($updates);

        return redirect()->route('app.staff.index')
            ->with('success', 'Staff member updated successfully.');
    }

    public function destroy(string $id)
    {
        $member = User::where('tenant_id', tenant('id'))
            ->whereIn('role', ['cashier', 'technician'])
            ->findOrFail($id);

        $member->delete();

        return redirect()->route('app.staff.index')
            ->with('success', 'Staff member deleted successfully.');
    }
}
