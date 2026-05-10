<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $customers = Customer::where('tenant_id', tenant('id'))
            ->latest()
            ->paginate(15);

        return view('app.customers.index', compact('customers'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('app.customers.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'nullable|email|max:150',
            'contact_number' => 'nullable|string|max:30',
        ]);

        $validated['tenant_id'] = tenant('id');

        Customer::create($validated);

        return redirect()->route('app.customers.index')
            ->with('success', 'Customer created successfully.');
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
        $customer = Customer::where('tenant_id', tenant('id'))
            ->findOrFail($id);

        return view('app.customers.edit', compact('customer'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $customer = Customer::where('tenant_id', tenant('id'))
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'nullable|email|max:150',
            'contact_number' => 'nullable|string|max:30',
        ]);

        $customer->update($validated);

        return redirect()->route('app.customers.index')
            ->with('success', 'Customer updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $customer = Customer::where('tenant_id', tenant('id'))
            ->findOrFail($id);

        $customer->delete();

        return redirect()->route('app.customers.index')
            ->with('success', 'Customer deleted successfully.');
    }
}
