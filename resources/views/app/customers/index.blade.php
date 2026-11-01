<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        <!-- Page Header -->
        <div class="mb-6">
            <x-page-summary-hero page="customers" eyebrow="Shop Customers" title="Customers"
                                 description="Find and update customer records." :stats="$pageSummary">
                <x-slot:actions>
                    <x-button href="{{ route('app.customers.create') }}" variant="primary">
                        <i class="fas fa-plus"></i> Add Customer
                    </x-button>
                </x-slot:actions>
            </x-page-summary-hero>
        </div>

        <!-- Customers Table -->
        <x-card>
            <form method="GET" action="{{ route('app.customers.index') }}" role="search" class="mb-5 flex flex-wrap items-end gap-3">
                <div class="min-w-0 flex-1">
                    <label for="customers-search" class="form-label">Customer name</label>
                    <input id="customers-search" name="q" type="search" value="{{ $search }}" maxlength="100" class="form-control w-full" placeholder="Search customer">
                </div>
                <x-list-sort id="customers-sort" :value="$sort" />
                <button type="submit" class="btn-secondary">Apply filters</button>
            </form>
            <x-active-filters :clear-url="route('app.customers.index')" />
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-b border-gray-200">
                        <tr class="bg-gray-50">
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Name</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Email</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Contact Number</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($customers as $customer)
                            <tr class="border-b border-gray-200 hover:bg-gray-50">
                                <td class="py-3 px-4 text-gray-900 font-medium">{{ $customer->name }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ $customer->email ?? 'N/A' }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ $customer->contact_number ?? 'N/A' }}</td>
                                <td class="py-3 px-4">
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route('app.customers.edit', $customer->id) }}"
                                           class="text-green-600 hover:text-green-900 text-sm font-medium">
                                            Edit
                                        </a>
                                        <form action="{{ route('app.customers.destroy', $customer->id) }}"
                                              method="POST" class="inline"
                                              data-confirm-title="Delete this customer?" data-confirm-message="This removes the customer contact from the directory. Check that you selected the correct customer.">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="text-red-600 hover:text-red-900 text-sm font-medium">
                                                Delete
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="py-8 text-center text-gray-500">
                                    @if ($search !== '')
                                        No matching customers. Try another name or clear the search.
                                    @else
                                        No customers yet. <a href="{{ route('app.customers.create') }}" class="text-green-600 hover:underline">Add a customer</a>
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>

        <!-- Pagination -->
        @if ($customers->hasPages())
            <div class="mt-6">
                <x-analytics-pagination :paginator="$customers" label="Customer pages" />
            </div>
        @endif
    </div>
</x-layouts.app>
