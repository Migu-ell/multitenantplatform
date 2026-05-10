<x-layouts.super-admin>
    <div class="max-w-7xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <h1 class="text-3xl font-bold text-gray-900">Dashboard</h1>
            <p class="text-gray-600 mt-2">Platform overview and statistics</p>
        </div>
        
        <!-- Stats Grid -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <x-stat-card 
                label="Total Tenants"
                value="{{ $totalTenants }}"
                color="green"
                icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 3c1.66 0 3 1.34 3 3s-1.34 3-3 3-3-1.34-3-3 1.34-3 3-3zm0 14.2c-2.5 0-4.71-1.28-6-3.22.03-1.99 4-3.08 6-3.08 1.99 0 5.97 1.09 6 3.08-1.29 1.94-3.5 3.22-6 3.22z"/></svg>'
            />
            
            <x-stat-card 
                label="Active Tenants"
                value="{{ $activeTenants }}"
                color="blue"
                icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-2 15l-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z"/></svg>'
            />
            
            <x-stat-card 
                label="Total Users"
                value="{{ $totalUsers }}"
                color="purple"
                icon='<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5s-3 1.34-3 3 1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.89 1.97 1.74 1.97 2.95V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>'
            />
        </div>
        
        <!-- Recent Activity -->
        <div class="mt-8 grid grid-cols-1 lg:grid-cols-2 gap-6">
            <x-card title="Recent Tenants" class="lg:col-span-2">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="border-b border-gray-200">
                            <tr>
                                <th class="text-left py-3 px-4 font-semibold text-gray-900">Shop Name</th>
                                <th class="text-left py-3 px-4 font-semibold text-gray-900">Owner</th>
                                <th class="text-left py-3 px-4 font-semibold text-gray-900">Status</th>
                                <th class="text-left py-3 px-4 font-semibold text-gray-900">Joined</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($recentTenants as $tenant)
                                <tr class="border-b border-gray-200 hover:bg-gray-50">
                                    <td class="py-3 px-4 text-gray-900">{{ $tenant->shop_name }}</td>
                                    <td class="py-3 px-4 text-gray-600">{{ $tenant->owner_name }}</td>
                                    <td class="py-3 px-4">
                                        <x-badge status="{{ $tenant->status }}">
                                            {{ ucfirst($tenant->status) }}
                                        </x-badge>
                                    </td>
                                    <td class="py-3 px-4 text-gray-600">{{ $tenant->created_at->format('M d, Y') }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="py-8 text-center text-gray-500">No tenants yet</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-card>
        </div>
    </div>
</x-layouts.super-admin>
