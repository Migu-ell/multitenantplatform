<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8 flex flex-wrap items-center justify-between gap-4">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">Staff Management</h1>
                <p class="text-gray-600 mt-2">Track cashier sales and technician workload</p>
            </div>
            <x-button href="{{ route('app.staff.create') }}" variant="primary">
                <i class="fas fa-plus"></i> Add Staff
            </x-button>
        </div>

        <!-- Cashiers -->
        <div class="mb-10">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-xl font-semibold text-gray-900">Cashiers</h2>
                <span class="text-sm text-gray-500">Total: {{ $cashiers->count() }}</span>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-6">
                @forelse ($cashiers as $member)
                    @php
                        $stats = $salesStats->get($member->id);
                        $totalSales = (int) ($stats->total_sales ?? 0);
                        $totalAmount = (float) ($stats->total_amount ?? 0);
                    @endphp
                    <x-card>
                        <div class="flex items-start justify-between">
                            <div>
                                <h3 class="text-lg font-semibold text-gray-900">{{ $member->name }}</h3>
                                <p class="text-sm text-gray-500">{{ $member->email }}</p>
                            </div>
                            <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}">
                                {{ $member->is_active ? 'Active' : 'Inactive' }}
                            </x-badge>
                        </div>

                        <div class="mt-4 grid grid-cols-2 gap-4">
                            <div class="rounded-lg border border-gray-100 p-3">
                                <p class="text-xs text-gray-500">Total Sales</p>
                                <p class="text-lg font-semibold text-gray-900">{{ $totalSales }}</p>
                            </div>
                            <div class="rounded-lg border border-gray-100 p-3">
                                <p class="text-xs text-gray-500">Total Amount</p>
                                <p class="text-lg font-semibold text-green-700">₱{{ number_format($totalAmount, 2) }}</p>
                            </div>
                        </div>

                        <div class="mt-4 flex items-center gap-3">
                            <a href="{{ route('app.staff.edit', $member->id) }}" class="text-sm font-medium text-green-700 hover:text-green-900">
                                Edit
                            </a>
                            <form action="{{ route('app.staff.destroy', $member->id) }}" method="POST" class="inline"
                                  onsubmit="return confirm('Are you sure?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-sm font-medium text-red-600 hover:text-red-800">
                                    Delete
                                </button>
                            </form>
                        </div>
                    </x-card>
                @empty
                    <x-card>
                        <p class="text-sm text-gray-500">No cashiers found. Add one to start tracking sales.</p>
                    </x-card>
                @endforelse
            </div>
        </div>

        <!-- Technicians -->
        <div>
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-xl font-semibold text-gray-900">Technicians</h2>
                <span class="text-sm text-gray-500">Total: {{ $technicians->count() }}</span>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-6">
                @forelse ($technicians as $member)
                    @php
                        $stats = $repairStats->get($member->id);
                        $inProgress = (int) ($stats->in_progress ?? 0);
                        $repaired = (int) ($stats->repaired ?? 0);
                    @endphp
                    <x-card>
                        <div class="flex items-start justify-between">
                            <div>
                                <h3 class="text-lg font-semibold text-gray-900">{{ $member->name }}</h3>
                                <p class="text-sm text-gray-500">{{ $member->email }}</p>
                            </div>
                            <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}">
                                {{ $member->is_active ? 'Active' : 'Inactive' }}
                            </x-badge>
                        </div>

                        <div class="mt-4 grid grid-cols-2 gap-4">
                            <div class="rounded-lg border border-gray-100 p-3">
                                <p class="text-xs text-gray-500">In Progress</p>
                                <p class="text-lg font-semibold text-gray-900">{{ $inProgress }}</p>
                            </div>
                            <div class="rounded-lg border border-gray-100 p-3">
                                <p class="text-xs text-gray-500">Repaired / Released</p>
                                <p class="text-lg font-semibold text-indigo-700">{{ $repaired }}</p>
                            </div>
                        </div>

                        <div class="mt-4 flex items-center gap-3">
                            <a href="{{ route('app.staff.edit', $member->id) }}" class="text-sm font-medium text-green-700 hover:text-green-900">
                                Edit
                            </a>
                            <form action="{{ route('app.staff.destroy', $member->id) }}" method="POST" class="inline"
                                  onsubmit="return confirm('Are you sure?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-sm font-medium text-red-600 hover:text-red-800">
                                    Delete
                                </button>
                            </form>
                        </div>
                    </x-card>
                @empty
                    <x-card>
                        <p class="text-sm text-gray-500">No technicians found. Add one to track repairs.</p>
                    </x-card>
                @endforelse
            </div>
        </div>
    </div>
</x-layouts.app>
