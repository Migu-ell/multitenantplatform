<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
            <div>
                <h1 class="page-heading">Staff Management</h1>
                <p class="page-subheading">Track cashier sales and technician workload</p>
            </div>
            <x-button href="{{ route('app.staff.create') }}" variant="primary">
                <i class="fas fa-plus"></i> Add Staff
            </x-button>
        </div>

        <div class="mb-8">
            <div class="mb-4 flex items-center justify-between">
                <h2 class="workspace-panel-title">Cashiers</h2>
                <span class="text-sm text-slate-600">{{ $cashiers->count() }} total</span>
            </div>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                @forelse ($cashiers as $member)
                    @php
                        $stats = $salesStats->get($member->id);
                        $totalSales = (int) ($stats->total_sales ?? 0);
                        $totalAmount = (float) ($stats->total_amount ?? 0);
                    @endphp
                    <x-card class="staff-card h-full">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="workspace-panel-title truncate">{{ $member->name }}</h3>
                                <p class="truncate text-sm text-slate-600">{{ $member->email }}</p>
                            </div>
                            <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}">
                                {{ $member->is_active ? 'Active' : 'Inactive' }}
                            </x-badge>
                        </div>

                        <div class="mt-4 grid grid-cols-2 gap-3">
                            <div class="rounded-lg bg-slate-50 p-3">
                                <p class="text-xs font-medium text-slate-600">Total Sales</p>
                                <p class="mt-1 text-lg font-semibold tabular-nums text-slate-950">{{ $totalSales }}</p>
                            </div>
                            <div class="rounded-lg bg-slate-50 p-3">
                                <p class="text-xs font-medium text-slate-600">Total Amount</p>
                                <p class="mt-1 break-words text-lg font-semibold tabular-nums text-emerald-700">₱{{ number_format($totalAmount, 2) }}</p>
                            </div>
                        </div>

                        <div class="mt-auto flex items-center gap-3 pt-4">
                            <a href="{{ route('app.staff.edit', $member->id) }}" class="text-sm font-semibold text-teal-700 hover:text-teal-900">
                                Edit
                            </a>
                            <form action="{{ route('app.staff.destroy', $member->id) }}" method="POST" class="inline"
                                  onsubmit="return confirm('Are you sure?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-sm font-semibold text-red-700 hover:text-red-900">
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

        <div>
            <div class="mb-4 flex items-center justify-between">
                <h2 class="workspace-panel-title">Technicians</h2>
                <span class="text-sm text-slate-600">{{ $technicians->count() }} total</span>
            </div>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                @forelse ($technicians as $member)
                    @php
                        $stats = $repairStats->get($member->id);
                        $inProgress = (int) ($stats->in_progress ?? 0);
                        $repaired = (int) ($stats->repaired ?? 0);
                    @endphp
                    <x-card class="staff-card h-full">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="workspace-panel-title truncate">{{ $member->name }}</h3>
                                <p class="truncate text-sm text-slate-600">{{ $member->email }}</p>
                            </div>
                            <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}">
                                {{ $member->is_active ? 'Active' : 'Inactive' }}
                            </x-badge>
                        </div>

                        <div class="mt-4 grid grid-cols-2 gap-3">
                            <div class="rounded-lg bg-slate-50 p-3">
                                <p class="text-xs font-medium text-slate-600">In Progress</p>
                                <p class="mt-1 text-lg font-semibold tabular-nums text-slate-950">{{ $inProgress }}</p>
                            </div>
                            <div class="rounded-lg bg-slate-50 p-3">
                                <p class="text-xs font-medium text-slate-600">Repaired / Released</p>
                                <p class="mt-1 text-lg font-semibold tabular-nums text-teal-700">{{ $repaired }}</p>
                            </div>
                        </div>

                        <div class="mt-auto flex items-center gap-3 pt-4">
                            <a href="{{ route('app.staff.edit', $member->id) }}" class="text-sm font-semibold text-teal-700 hover:text-teal-900">
                                Edit
                            </a>
                            <form action="{{ route('app.staff.destroy', $member->id) }}" method="POST" class="inline"
                                  onsubmit="return confirm('Are you sure?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-sm font-semibold text-red-700 hover:text-red-900">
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
