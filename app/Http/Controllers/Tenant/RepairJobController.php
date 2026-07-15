<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\RepairJob;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class RepairJobController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        Gate::authorize('viewAny', RepairJob::class);
        $repairJobsQuery = RepairJob::with('customer')
            ->when(request('status'), function ($query, $status) {
                $query->where('status', $status);
            });

        if (auth()->user()->role === 'technician') {
            $repairJobsQuery->where('technician_id', auth()->id());
        }

        $repairJobs = $repairJobsQuery->latest()->paginate(15);

        return view('app.repair-jobs.index', compact('repairJobs'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        Gate::authorize('create', RepairJob::class);

        $customers = Customer::orderBy('name')
            ->get();
        $technicians = User::where('role', 'technician')
            ->orderBy('name')
            ->get();

        $defaultTechnicianId = auth()->user()->role === 'technician'
            ? auth()->id()
            : null;

        return view('app.repair-jobs.create', compact('customers', 'technicians', 'defaultTechnicianId'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        Gate::authorize('create', RepairJob::class);

        $technicianRule = Rule::exists(User::class, 'id')
            ->where('role', 'technician');

        $customerRule = Rule::exists(Customer::class, 'id');

        $validated = $request->validate([
            'customer_id' => ['nullable', $customerRule],
            'technician_id' => auth()->user()->role === 'technician'
                ? ['nullable', $technicianRule]
                : ['required', $technicianRule],
            'device' => 'required|string|max:150',
            'issue_description' => 'nullable|string',
            'status' => 'required|in:pending,in_progress,completed,released',
            'estimated_cost' => 'nullable|numeric|min:0',
        ]);

        if (auth()->user()->role === 'technician') {
            $validated['technician_id'] = auth()->id();
        }

        if (in_array($validated['status'], ['completed', 'released'], true)) {
            $validated['completed_at'] = Carbon::now();
        }

        RepairJob::create($validated);

        return redirect()->route('app.repair-jobs.index')
            ->with('success', 'Repair job created successfully.');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        abort(404);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $repairJob = RepairJob::findOrFail($id);
        Gate::authorize('update', $repairJob);

        if (auth()->user()->role === 'technician') {
            if ($repairJob->technician_id !== auth()->id()) {
                abort(403, 'You can only edit jobs assigned to you.');
            }

            return view('app.repair-jobs.edit', [
                'repairJob' => $repairJob,
                'isTechnician' => true,
            ]);
        }

        $customers = Customer::orderBy('name')
            ->get();
        $technicians = User::where('role', 'technician')
            ->orderBy('name')
            ->get();

        return view('app.repair-jobs.edit', compact('repairJob', 'customers', 'technicians'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $repairJob = RepairJob::findOrFail($id);
        Gate::authorize('update', $repairJob);

        if (auth()->user()->role === 'technician') {
            if ($repairJob->technician_id !== auth()->id()) {
                abort(403, 'You can only update jobs assigned to you.');
            }

            $validated = $request->validate([
                'status' => 'required|in:pending,in_progress,completed,released',
                'technician_notes' => 'nullable|string',
            ]);

            if (in_array($validated['status'], ['completed', 'released'], true) && ! $repairJob->completed_at) {
                $validated['completed_at'] = Carbon::now();
            }

            $repairJob->update($validated);

            return redirect()->route('app.repair-jobs.index')
                ->with('success', 'Repair job updated successfully.');
        }

        $technicianRule = Rule::exists(User::class, 'id')
            ->where('role', 'technician');

        $customerRule = Rule::exists(Customer::class, 'id');

        $validated = $request->validate([
            'customer_id' => ['nullable', $customerRule],
            'technician_id' => auth()->user()->role === 'technician'
                ? ['nullable', $technicianRule]
                : ['required', $technicianRule],
            'device' => 'required|string|max:150',
            'issue_description' => 'nullable|string',
            'status' => 'required|in:pending,in_progress,completed,released',
            'estimated_cost' => 'nullable|numeric|min:0',
        ]);

        if (auth()->user()->role === 'technician') {
            $validated['technician_id'] = auth()->id();
        }

        if (in_array($validated['status'], ['completed', 'released'], true) && ! $repairJob->completed_at) {
            $validated['completed_at'] = Carbon::now();
        }

        $repairJob->update($validated);

        return redirect()->route('app.repair-jobs.index')
            ->with('success', 'Repair job updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $repairJob = RepairJob::findOrFail($id);
        Gate::authorize('delete', $repairJob);

        $repairJob->delete();

        return redirect()->route('app.repair-jobs.index')
            ->with('success', 'Repair job deleted successfully.');
    }
}
