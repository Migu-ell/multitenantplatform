<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateRepairCustomerContactRequest;
use App\Models\Customer;
use App\Models\RepairJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RepairCustomerContactController extends Controller
{
    public function edit(RepairJob $repairJob, Customer $customer)
    {
        $this->authorizeContact($repairJob, $customer);

        return view('app.repair-jobs.customer-contact-edit', compact('repairJob', 'customer'));
    }

    public function update(UpdateRepairCustomerContactRequest $request, RepairJob $repairJob, Customer $customer)
    {
        DB::connection('tenant')->transaction(function () use ($request, $repairJob, $customer): void {
            $freshJob = RepairJob::query()->lockForUpdate()->findOrFail($repairJob->getKey());
            $this->authorizeContact($freshJob, $customer);
            $customer->update($request->validated());
        });

        return redirect()->route('app.repair-jobs.edit', $repairJob)
            ->with('success', 'Customer contact updated.');
    }

    private function authorizeContact(RepairJob $repairJob, Customer $customer): void
    {
        abort_unless((int) $repairJob->customer_id === (int) $customer->getKey(), 404);
        Gate::authorize('update', $repairJob);
        Gate::authorize('update', $customer);
    }
}
