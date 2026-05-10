<x-layouts.super-admin>
    <div class="max-w-7xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8 flex justify-between items-center">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">Tenants Management</h1>
                <p class="text-gray-600 mt-2">Manage all shop tenants on the platform</p>
            </div>
            <x-button href="{{ route('admin.tenants.create') }}" variant="primary">
                <i class="fas fa-plus"></i> New Tenant
            </x-button>
        </div>
        
        @if ($errors->has('admin_password'))
            <div class="mb-4 p-3 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700">
                {{ $errors->first('admin_password') }}
            </div>
        @endif

        <!-- Tenants Table -->
        <x-card>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-b border-gray-200">
                        <tr class="bg-gray-50">
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Shop Name</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Owner</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Email</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Domain</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Status</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($tenants as $tenant)
                            <tr class="border-b border-gray-200 hover:bg-gray-50">
                                <td class="py-3 px-4 text-gray-900 font-medium">{{ $tenant->shop_name }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ $tenant->owner_name }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ $tenant->email }}</td>
                                <td class="py-3 px-4 text-gray-600 font-mono text-xs">{{ $tenant->domains->first()?->domain ?? 'N/A' }}</td>
                                <td class="py-3 px-4">
                                    <x-badge status="{{ $tenant->status }}">
                                        {{ ucfirst($tenant->status) }}
                                    </x-badge>
                                </td>
                                <td class="py-3 px-4">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <a href="{{ route('admin.tenants.show', $tenant->id) }}" 
                                           class="text-blue-600 hover:text-blue-900 text-sm font-medium">
                                            View
                                        </a>
                                        <a href="{{ route('admin.tenants.edit', $tenant->id) }}" 
                                           class="text-green-600 hover:text-green-900 text-sm font-medium">
                                            Edit
                                        </a>
                                        <form action="{{ route('admin.tenants.destroy', $tenant->id) }}" 
                                              method="POST" class="inline"
                                              onsubmit="return confirm('Are you sure?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="text-red-600 hover:text-red-900 text-sm font-medium">
                                                Delete
                                            </button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.tenants.repair', $tenant) }}"
                                              class="flex flex-wrap items-center gap-2">
                                            @csrf
                                            <input type="password" name="admin_password"
                                                placeholder="New admin password (if missing)"
                                                autocomplete="new-password"
                                                class="w-52 rounded-md border-gray-300 text-xs shadow-sm focus:border-green-500 focus:ring-green-500">
                                            <button type="submit" class="text-indigo-600 hover:text-indigo-900 text-sm font-medium">
                                                Repair Admin
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="py-8 text-center text-gray-500">
                                    No tenants found. <a href="{{ route('admin.tenants.create') }}" class="text-green-600 hover:underline">Create one</a>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
        
        <!-- Pagination -->
        @if ($tenants->hasPages())
            <div class="mt-6">
                {{ $tenants->links() }}
            </div>
        @endif
    </div>
</x-layouts.super-admin>
