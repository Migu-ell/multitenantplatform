<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreRepairJobRequest;
use App\Models\Customer;
use App\Models\RepairJob;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class RepairJobController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, BuildTenantPageSummary $buildPageSummary)
    {
        Gate::authorize('viewAny', RepairJob::class);
        $status = $request->input('status');
        $status = in_array($status, ['pending', 'in_progress', 'completed', 'released', 'ongoing'], true) ? $status : null;
        $sort = $request->input('sort');
        $sort = in_array($sort, ['newest', 'oldest', 'name_asc', 'name_desc', 'device_asc', 'device_desc'], true) ? $sort : 'newest';
        $perPage = $request->input('per_page', 15);
        $perPage = is_scalar($perPage) ? (int) $perPage : 15;
        $perPage = in_array($perPage, [10, 15, 25, 50], true) ? $perPage : 15;
        $repairJobsQuery = RepairJob::with('customer')
            ->when($status, function ($query) use ($status): void {
                $status === 'ongoing'
                    ? $query->whereIn('repair_jobs.status', ['pending', 'in_progress'])
                    : $query->where('repair_jobs.status', $status);
            });

        if (auth()->user()->role === 'technician') {
            $repairJobsQuery->where('repair_jobs.technician_id', auth()->id());
        }

        if (in_array($sort, ['name_asc', 'name_desc'], true)) {
            $repairJobsQuery->leftJoin('customers', 'customers.id', '=', 'repair_jobs.customer_id')
                ->select('repair_jobs.*')
                ->orderBy('customers.name', $sort === 'name_asc' ? 'asc' : 'desc');
        } elseif (in_array($sort, ['device_asc', 'device_desc'], true)) {
            $repairJobsQuery->orderBy('repair_jobs.device', $sort === 'device_asc' ? 'asc' : 'desc');
        } else {
            $repairJobsQuery->orderBy('repair_jobs.created_at', $sort === 'oldest' ? 'asc' : 'desc');
        }

        $repairJobs = $repairJobsQuery->orderBy('repair_jobs.id', $sort === 'oldest' ? 'asc' : 'desc')
            ->paginate($perPage)->withQueryString();

        $pageSummary = $buildPageSummary->forPage('repairs', $request->user());

        return view('app.repair-jobs.index', compact('repairJobs', 'sort', 'perPage', 'status', 'pageSummary'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        Gate::authorize('create', RepairJob::class);

        $customers = Customer::orderBy('name')
            ->get();
        $technicians = User::where('role', 'technician')->where('is_active', true)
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
    public function store(StoreRepairJobRequest $request)
    {
        $validated = $request->validated();
        $jobAttributes = collect($validated)->only(['customer_id', 'technician_id', 'device', 'issue_description', 'status', 'estimated_cost'])->all();

        if (in_array($validated['status'], ['completed', 'released'], true)) {
            $jobAttributes['completed_at'] = Carbon::now();
        }

        DB::connection('tenant')->transaction(function () use ($validated, $jobAttributes): void {
            if (empty($validated['customer_id'])) {
                $customer = Customer::create([
                    'name' => $validated['new_customer_name'],
                    'contact_number' => $validated['new_customer_contact_number'] ?? null,
                    'email' => $validated['new_customer_email'] ?? null,
                    'address' => $validated['new_customer_address'] ?? null,
                ]);
                $jobAttributes['customer_id'] = $customer->id;
            }

            RepairJob::create($jobAttributes);
        });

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
        $repairJob = RepairJob::with('customer')->findOrFail($id);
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
            ->where(function ($query) use ($repairJob): void {
                $query->where('is_active', true)->orWhereKey($repairJob->technician_id);
            })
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
            'technician_id' => ['nullable', $technicianRule],
            'device' => 'required|string|max:150',
            'issue_description' => 'nullable|string',
            'status' => 'required|in:pending,in_progress,completed,released',
            'estimated_cost' => 'nullable|numeric|min:0',
        ]);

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
