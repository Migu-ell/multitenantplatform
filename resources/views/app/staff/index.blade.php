<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        <div class="mb-6">
            <x-page-summary-hero page="staff" eyebrow="Shop Staff" title="Staff"
                                 description="Cashier sales and assigned repairs" :stats="$pageSummary">
                <x-slot:actions>
                    <x-button href="{{ route('app.staff.create') }}" variant="primary">
                        <i class="fas fa-plus"></i> Add Staff
                    </x-button>
                </x-slot:actions>
            </x-page-summary-hero>
        </div>

        <form method="GET" action="{{ route('app.staff.index') }}" class="mb-7 flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-4">
            <div class="min-w-48 flex-1">
                <label for="staff-search" class="mb-1 block text-sm font-medium text-slate-700">Search staff</label>
                <input id="staff-search" name="search" type="search" value="{{ $search }}" placeholder="Name, username or email" class="min-h-11 w-full rounded-lg border border-slate-300 px-3 text-sm focus:ring-2 focus:ring-emerald-600">
            </div>
            <div>
                <label for="staff-status" class="mb-1 block text-sm font-medium text-slate-700">Status</label>
                <select id="staff-status" name="status" class="min-h-11 rounded-lg border border-slate-300 bg-white px-3 text-sm focus:ring-2 focus:ring-emerald-600">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                </select>
            </div>
            <div>
                <label for="staff-sort" class="mb-1 block text-sm font-medium text-slate-700">Sort</label>
                <select id="staff-sort" name="sort" class="min-h-11 rounded-lg border border-slate-300 bg-white px-3 text-sm focus:ring-2 focus:ring-emerald-600">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="name_asc" @selected($sort === 'name_asc')>Name A–Z</option>
                    <option value="name_desc" @selected($sort === 'name_desc')>Name Z–A</option>
                </select>
            </div>
            <div>
                <label for="staff-per-page" class="mb-1 block text-sm font-medium text-slate-700">Rows per role</label>
                <select id="staff-per-page" name="per_page" class="min-h-11 min-w-24 rounded-lg border border-slate-300 bg-white pl-3 pr-10 text-base focus:ring-2 focus:ring-emerald-600">
                    @foreach ([10, 15, 25, 50] as $size)<option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>@endforeach
                </select>
            </div>
            <button type="submit" class="btn-secondary min-h-11">Apply filters</button>
        </form>

        <div class="mb-8">
            <div class="mb-4 flex items-center justify-between">
                <h2 class="workspace-panel-title">Cashiers</h2>
                <span class="text-sm text-slate-600">{{ $cashiers->total() }} matching</span>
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
                                <p class="truncate text-sm text-slate-600">{{ $member->username ? '@'.$member->username : 'Set a username to switch sign-in' }}</p>
                                @if ($member->email)<p class="truncate text-xs text-slate-500">{{ $member->email }}</p>@endif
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
                                  data-confirm-title="Deactivate staff member?" data-confirm-message="This staff member will lose access to the shop.">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-sm font-semibold text-red-700 hover:text-red-900">
                                    Deactivate
                                </button>
                            </form>
                        </div>
                    </x-card>
                @empty
                    <x-card>
                        <p class="text-sm text-gray-500">No cashiers yet. Add a cashier to record sales.</p>
                    </x-card>
                @endforelse
            </div>
            @if ($cashiers->hasPages())<div class="mt-4"><x-analytics-pagination :paginator="$cashiers" label="Cashier pages" /></div>@endif
        </div>

        <div>
            <div class="mb-4 flex items-center justify-between">
                <h2 class="workspace-panel-title">Technicians</h2>
                <span class="text-sm text-slate-600">{{ $technicians->total() }} matching</span>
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
                                <p class="truncate text-sm text-slate-600">{{ $member->username ? '@'.$member->username : 'Set a username to switch sign-in' }}</p>
                                @if ($member->email)<p class="truncate text-xs text-slate-500">{{ $member->email }}</p>@endif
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
                                  data-confirm-title="Deactivate staff member?" data-confirm-message="This staff member will lose access to the shop.">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-sm font-semibold text-red-700 hover:text-red-900">
                                    Deactivate
                                </button>
                            </form>
                        </div>
                    </x-card>
                @empty
                    <x-card>
                        <p class="text-sm text-gray-500">No technicians yet. Add a technician to assign repairs.</p>
                    </x-card>
                @endforelse
            </div>
            @if ($technicians->hasPages())<div class="mt-4"><x-analytics-pagination :paginator="$technicians" label="Technician pages" /></div>@endif
        </div>
    </div>
</x-layouts.app>
