<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8 flex justify-between items-center">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">Customers</h1>
                <p class="text-gray-600 mt-2">Manage your customer database</p>
            </div>
            <x-button href="{{ route('app.customers.create') }}" variant="primary">
                <i class="fas fa-plus"></i> Add Customer
            </x-button>
        </div>
        
        <!-- Customers Table -->
        <x-card>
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
                                              onsubmit="return confirm('Are you sure?')">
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
                                    No customers found. <a href="{{ route('app.customers.create') }}" class="text-green-600 hover:underline">Add one</a>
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
                {{ $customers->links() }}
            </div>
        @endif
    </div>
</x-layouts.app>
