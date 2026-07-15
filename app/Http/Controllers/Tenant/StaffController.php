<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreStaffRequest;
use App\Http\Requests\Tenant\UpdateStaffRequest;
use App\Models\RepairJob;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class StaffController extends Controller
{
    public function index()
    {
        Gate::authorize('viewAny', User::class);
        $cashiers = User::where('role', 'cashier')
            ->orderBy('name')
            ->get();

        $technicians = User::where('role', 'technician')
            ->orderBy('name')
            ->get();

        $salesStats = Sale::selectRaw('cashier_id, COUNT(*) as total_sales, COALESCE(SUM(total_amount), 0) as total_amount')
            ->groupBy('cashier_id')
            ->get()
            ->keyBy('cashier_id');

        $repairStats = RepairJob::selectRaw("technician_id, SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as in_progress, SUM(CASE WHEN status IN ('completed', 'released') THEN 1 ELSE 0 END) as repaired")
            ->groupBy('technician_id')
            ->get()
            ->keyBy('technician_id');

        return view('app.staff.index', compact('cashiers', 'technicians', 'salesStats', 'repairStats'));
    }

    public function create()
    {
        Gate::authorize('create', User::class);

        return view('app.staff.create');
    }

    public function store(StoreStaffRequest $request)
    {
        $validated = $request->validated();

        User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'role' => $validated['role'],
            'is_active' => true,
        ]);

        return redirect()->route('app.staff.index')
            ->with('success', 'Staff member created successfully.');
    }

    public function edit(string $id)
    {
        $member = User::whereIn('role', ['cashier', 'technician'])
            ->findOrFail($id);
        Gate::authorize('update', $member);

        return view('app.staff.edit', compact('member'));
    }

    public function update(UpdateStaffRequest $request, string $id)
    {
        $member = User::whereIn('role', ['cashier', 'technician'])
            ->findOrFail($id);
        Gate::authorize('update', $member);

        $validated = $request->validated();

        $updates = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
        ];

        if (! empty($validated['password'])) {
            $updates['password'] = $validated['password'];
        }

        $member->update($updates);

        return redirect()->route('app.staff.index')
            ->with('success', 'Staff member updated successfully.');
    }

    public function destroy(string $id)
    {
        $member = User::whereIn('role', ['cashier', 'technician'])
            ->findOrFail($id);
        Gate::authorize('delete', $member);

        $member->update(['is_active' => false]);

        return redirect()->route('app.staff.index')
            ->with('success', 'Staff member deactivated successfully.');
    }
}
