<x-layouts.super-admin>
    <div class="max-w-5xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('admin.tenants.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Tenants
            </a>
            <div class="flex justify-between items-start">
                <div>
                    <h1 class="text-3xl font-bold text-gray-900">{{ $tenant->shop_name }}</h1>
                    <p class="text-gray-600 mt-2">Tenant ID: {{ $tenant->id }}</p>
                </div>
                <div class="flex gap-2">
                    <x-button href="{{ route('admin.tenants.edit', $tenant->id) }}" variant="secondary" size="sm">
                        <i class="fas fa-edit"></i> Edit
                    </x-button>
                </div>
            </div>
        </div>
        
        <!-- Tenant Info -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-8">
            <x-card title="Tenant Information">
                <div class="space-y-4">
                    <div>
                        <p class="text-sm text-gray-600">Shop Name</p>
                        <p class="text-lg font-semibold text-gray-900">{{ $tenant->shop_name }}</p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600">Owner</p>
                        <p class="text-lg font-semibold text-gray-900">{{ $tenant->owner_name }}</p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600">Email</p>
                        <p class="text-sm text-gray-900">{{ $tenant->email }}</p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600">Phone</p>
                        <p class="text-sm text-gray-900">{{ $tenant->phone_number ?? 'N/A' }}</p>
                    </div>
                </div>
            </x-card>
            
            <x-card title="Tenant Status">
                <div class="space-y-4">
                    <div>
                        <p class="text-sm text-gray-600">Status</p>
                        <x-badge status="{{ $tenant->status }}" class="mt-1">
                            {{ ucfirst($tenant->status) }}
                        </x-badge>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600">Domain</p>
                        <p class="text-sm font-mono text-gray-900">{{ $tenant->domains->first()?->domain ?? 'N/A' }}</p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600">Created</p>
                        <p class="text-sm text-gray-900">{{ $tenant->created_at->format('M d, Y H:i') }}</p>
                    </div>
                </div>
            </x-card>
        </div>
        
        <!-- Staff Management -->
        <x-card title="Staff Members ({{ $staff->count() }})" class="lg:col-span-2">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-b border-gray-200">
                        <tr class="bg-gray-50">
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Name</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Email</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Role</th>
                            <th class="text-left py-3 px-4 font-semibold text-gray-900">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($staff as $member)
                            <tr class="border-b border-gray-200 hover:bg-gray-50">
                                <td class="py-3 px-4 text-gray-900 font-medium">{{ $member->name }}</td>
                                <td class="py-3 px-4 text-gray-600">{{ $member->email }}</td>
                                <td class="py-3 px-4">
                                    <x-badge status="{{ $member->role }}">
                                        {{ ucfirst(str_replace('_', ' ', $member->role)) }}
                                    </x-badge>
                                </td>
                                <td class="py-3 px-4">
                                    <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}">
                                        {{ $member->is_active ? 'Active' : 'Inactive' }}
                                    </x-badge>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="py-8 text-center text-gray-500">No staff members</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
    </div>
</x-layouts.super-admin>
