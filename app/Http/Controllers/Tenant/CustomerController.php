<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreCustomerRequest;
use App\Http\Requests\Tenant\UpdateCustomerRequest;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CustomerController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, BuildTenantPageSummary $buildPageSummary)
    {
        Gate::authorize('viewAny', Customer::class);
        $request->validate(['sort' => ['nullable', 'in:newest,oldest,name_asc,name_desc'], 'q' => ['nullable', 'string', 'max:100']]);
        $sort = $request->query('sort', 'newest');
        $search = trim((string) $request->query('q', ''));
        $query = Customer::query()->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'));
        if (in_array($sort, ['name_asc', 'name_desc'], true)) {
            $query->orderBy('name', $sort === 'name_asc' ? 'asc' : 'desc')->orderBy('id');
        } else {
            $query->orderBy('created_at', $sort === 'oldest' ? 'asc' : 'desc')->orderBy('id', $sort === 'oldest' ? 'asc' : 'desc');
        }
        $perPage = in_array($request->query('per_page'), ['10', '15', '25', '50'], true) ? (int) $request->query('per_page') : 15;
        $customers = $query->paginate($perPage)->withQueryString();

        $pageSummary = $buildPageSummary->forPage('customers');

        return view('app.customers.index', compact('customers', 'sort', 'search', 'pageSummary'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        Gate::authorize('create', Customer::class);

        return view('app.customers.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreCustomerRequest $request)
    {
        Customer::create($request->validated());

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
    public function edit(Customer $customer)
    {
        Gate::authorize('update', $customer);

        return view('app.customers.edit', compact('customer'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateCustomerRequest $request, Customer $customer)
    {
        $customer->update($request->validated());

        return redirect()->route('app.customers.index')
            ->with('success', 'Customer updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Customer $customer)
    {
        Gate::authorize('delete', $customer);
        $customer->delete();

        return redirect()->route('app.customers.index')
            ->with('success', 'Customer deleted successfully.');
    }
}
