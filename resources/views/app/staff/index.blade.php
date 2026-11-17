<x-layouts.app>
    <div class="max-w-7xl mx-auto">
        <div class="mb-6">
            <x-page-summary-hero page="staff" eyebrow="Shop Staff" title="Staff"
                                 description="Manage cashier, technician, and inventory clerk accounts." :stats="$pageSummary">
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
            <div class="w-full sm:w-40">
                <label for="staff-status" class="mb-1 block text-sm font-medium text-slate-700">Status</label>
                <select id="staff-status" name="status" class="h-11 w-full rounded-lg border border-slate-300 bg-white pl-3 pr-10 text-sm focus:ring-2 focus:ring-emerald-600">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                </select>
            </div>
            <div class="w-full sm:w-40">
                <label for="staff-sort" class="mb-1 block text-sm font-medium text-slate-700">Sort</label>
                <select id="staff-sort" name="sort" class="h-11 w-full rounded-lg border border-slate-300 bg-white pl-3 pr-10 text-sm focus:ring-2 focus:ring-emerald-600">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="name_asc" @selected($sort === 'name_asc')>Name A–Z</option>
                    <option value="name_desc" @selected($sort === 'name_desc')>Name Z–A</option>
                </select>
            </div>
            <div class="w-full sm:w-40">
                <label for="staff-per-page" class="mb-1 block text-sm font-medium text-slate-700">Rows per role</label>
                <select id="staff-per-page" name="per_page" class="h-11 w-full rounded-lg border border-slate-300 bg-white pl-3 pr-10 text-sm focus:ring-2 focus:ring-emerald-600">
                    @foreach ([10, 15, 25, 50] as $size)<option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>@endforeach
                </select>
            </div>
            <button type="submit" class="btn-secondary min-h-11">Apply filters</button>
        </form>

        <x-active-filters :clear-url="route('app.staff.index')" />
        <div class="mb-8">
            <div class="mb-4 flex items-center justify-between">
                <h2 id="cashiers-heading" class="workspace-panel-title scroll-mt-6">Cashiers</h2>
                <span class="text-sm text-slate-600">{{ $cashiers->total() }} matching</span>
            </div>
            <ul class="divide-y divide-slate-200 overflow-hidden rounded-lg border border-slate-200 bg-white" aria-label="Cashiers">
                @forelse ($cashiers as $member)
                    @php
                        $stats = $salesStats->get($member->id);
                        $totalSales = (int) ($stats->total_sales ?? 0);
                        $totalAmount = (float) ($stats->total_amount ?? 0);
                    @endphp
                    <li class="grid items-center gap-4 p-4 lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)_auto]">
                        <div class="flex min-w-0 items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="break-words text-sm font-semibold text-slate-900">{{ $member->name }}</h3>
                                <p class="break-words text-sm text-slate-600">{{ $member->username ? '@'.$member->username : 'No username' }}</p>
                                @if ($member->email)<p class="break-all text-xs text-slate-500">{{ $member->email }}</p>@endif
                            </div>
                            <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}">
                                {{ $member->is_active ? 'Active' : 'Inactive' }}
                            </x-badge>
                        </div>

                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <p class="text-xs font-medium text-slate-600">Total Sales</p>
                                <p class="mt-1 text-lg font-semibold tabular-nums text-slate-950">{{ $totalSales }}</p>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-slate-600">Total Amount</p>
                                <p class="mt-1 break-words text-lg font-semibold tabular-nums text-emerald-700">₱{{ number_format($totalAmount, 2) }}</p>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-4">
                            <a href="{{ route('app.staff.edit', $member->id) }}" class="text-sm font-semibold text-teal-700 hover:text-teal-900">
                                Edit
                            </a>
                            @if ($member->is_active)
                            <form action="{{ route('app.staff.destroy', $member->id) }}" method="POST" class="inline"
                                  data-confirm-title="Deactivate staff member?" data-confirm-message="This staff member will lose access to the shop.">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-sm font-semibold text-red-700 hover:text-red-900">
                                    Deactivate
                                </button>
                            </form>
                            @else
                                <form action="{{ route('app.staff.activate', $member->id) }}" method="POST" class="inline">
                                    @csrf
                                    @method('PATCH')
                                    <button type="submit" class="text-sm font-semibold text-teal-700 hover:text-teal-900">Activate</button>
                                </form>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="p-5">
                        <p class="text-sm text-gray-500">No cashiers yet. Add a cashier to record sales.</p>
                    </li>
                @endforelse
            </ul>
            <div class="mt-4"><x-analytics-pagination :paginator="$cashiers" label="Cashier pages" :show-controls="true" /></div>
        </div>

        <div>
            <div class="mb-4 flex items-center justify-between">
                <h2 id="technicians-heading" class="workspace-panel-title scroll-mt-6">Technicians</h2>
                <span class="text-sm text-slate-600">{{ $technicians->total() }} matching</span>
            </div>
            <ul class="divide-y divide-slate-200 overflow-hidden rounded-lg border border-slate-200 bg-white" aria-label="Technicians">
                @forelse ($technicians as $member)
                    @php
                        $stats = $repairStats->get($member->id);
                        $inProgress = (int) ($stats->in_progress ?? 0);
                        $repaired = (int) ($stats->repaired ?? 0);
                    @endphp
                    <li class="grid items-center gap-4 p-4 lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)_auto]">
                        <div class="flex min-w-0 items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="break-words text-sm font-semibold text-slate-900">{{ $member->name }}</h3>
                                <p class="break-words text-sm text-slate-600">{{ $member->username ? '@'.$member->username : 'No username' }}</p>
                                @if ($member->email)<p class="break-all text-xs text-slate-500">{{ $member->email }}</p>@endif
                            </div>
                            <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}">
                                {{ $member->is_active ? 'Active' : 'Inactive' }}
                            </x-badge>
                        </div>

                        @if (tenant()->allowsRepairs())
                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <p class="text-xs font-medium text-slate-600">In Progress</p>
                                <p class="mt-1 text-lg font-semibold tabular-nums text-slate-950">{{ $inProgress }}</p>
                            </div>
                            <div>
                                <p class="text-xs font-medium text-slate-600">Repaired / Released</p>
                                <p class="mt-1 text-lg font-semibold tabular-nums text-teal-700">{{ $repaired }}</p>
                            </div>
                        </div>
                        @endif

                        <div class="flex flex-wrap items-center gap-4">
                            <a href="{{ route('app.staff.edit', $member->id) }}" class="text-sm font-semibold text-teal-700 hover:text-teal-900">
                                Edit
                            </a>
                            @if ($member->is_active)
                            <form action="{{ route('app.staff.destroy', $member->id) }}" method="POST" class="inline"
                                  data-confirm-title="Deactivate staff member?" data-confirm-message="This staff member will lose access to the shop.">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-sm font-semibold text-red-700 hover:text-red-900">
                                    Deactivate
                                </button>
                            </form>
                            @else
                                <form action="{{ route('app.staff.activate', $member->id) }}" method="POST" class="inline">
                                    @csrf
                                    @method('PATCH')
                                    <button type="submit" class="text-sm font-semibold text-teal-700 hover:text-teal-900">Activate</button>
                                </form>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="p-5">
                        <p class="text-sm text-gray-500">No technicians yet. Add a technician to assign repairs.</p>
                    </li>
                @endforelse
            </ul>
            <div class="mt-4"><x-analytics-pagination :paginator="$technicians" label="Technician pages" :show-controls="true" /></div>
        </div>

        <div class="mt-8">
            <div class="mb-4 flex items-center justify-between gap-4">
                <h2 id="inventory-clerks-heading" class="workspace-panel-title scroll-mt-6">Inventory Clerks</h2>
                <span class="text-sm text-slate-600">{{ $inventoryClerks->total() }} matching</span>
            </div>
            <ul class="divide-y divide-slate-200 overflow-hidden rounded-lg border border-slate-200 bg-white" aria-labelledby="inventory-clerks-heading">
                @forelse ($inventoryClerks as $member)
                    <li class="grid items-center gap-4 p-4 sm:grid-cols-[minmax(0,1fr)_auto]">
                        <div class="flex min-w-0 items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="break-words text-sm font-semibold text-slate-900">{{ $member->name }}</h3>
                                <p class="break-words text-sm text-slate-600">{{ $member->username ? '@'.$member->username : 'No username' }}</p>
                                @if ($member->email)<p class="break-all text-xs text-slate-500">{{ $member->email }}</p>@endif
                                <p class="mt-1 text-xs text-slate-600">
                                    @if ($member->can_create_products && $member->can_manage_pricing)
                                        Can add products and manage pricing
                                    @elseif ($member->can_create_products)
                                        Can add product drafts
                                    @elseif ($member->can_manage_pricing)
                                        Can manage pricing
                                    @else
                                        Standard inventory access
                                    @endif
                                </p>
                            </div>
                            <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}">
                                {{ $member->is_active ? 'Active' : 'Inactive' }}
                            </x-badge>
                        </div>
                        <div class="flex flex-wrap items-center gap-4">
                            <a href="{{ route('app.staff.edit', $member->id) }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-teal-700 hover:text-teal-900" aria-label="Edit {{ $member->name }}">Edit</a>
                            @if ($member->is_active)
                                <form action="{{ route('app.staff.destroy', $member->id) }}" method="POST"
                                      data-confirm-title="Deactivate staff member?" data-confirm-message="This staff member will lose access to the shop.">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="min-h-11 text-sm font-semibold text-red-700 hover:text-red-900" aria-label="Deactivate {{ $member->name }}">Deactivate</button>
                                </form>
                            @else
                                <form action="{{ route('app.staff.activate', $member->id) }}" method="POST">
                                    @csrf
                                    @method('PATCH')
                                    <button type="submit" class="min-h-11 text-sm font-semibold text-teal-700 hover:text-teal-900" aria-label="Activate {{ $member->name }}">Activate</button>
                                </form>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="p-5 text-sm text-slate-600">No inventory clerks match these filters.</li>
                @endforelse
            </ul>
            <div class="mt-4"><x-analytics-pagination :paginator="$inventoryClerks" label="Inventory clerk pages" :show-controls="true" /></div>
        </div>
    </div>
</x-layouts.app>
