<x-layouts.super-admin :fixed-viewport="true">
    @php
        $sort = $sort ?? request('sort', 'newest');
        $activeFilters = collect([
            request('q'),
            request('status'),
            $sort !== 'newest' ? $sort : null,
        ])->filter()->count();
        $sortLabels = [
            'newest' => 'Newest first',
            'oldest' => 'Oldest first',
            'name_asc' => 'Name A-Z',
            'name_desc' => 'Name Z-A',
            'status' => 'Status',
        ];
        $provisioningPolling = [
            'endpoint' => route('admin.tenants.provisioning-snapshot'),
            'initialUpdatedAt' => now()->toISOString(),
            'intervalMs' => 3000,
            'staleAfterMs' => 15000,
            'tenants' => $tenants->take(50)->map(static fn ($tenant): array => [
                'id' => (string) $tenant->getTenantKey(),
                'name' => (string) $tenant->shop_name,
                'status' => (string) $tenant->status,
                'requested_status' => $tenant->requested_status === null ? null : (string) $tenant->requested_status,
                'attempt_state' => $tenant->status === 'pending' ? 'pending' : null,
                'current_stage' => $tenant->status === 'pending' ? 'pending' : null,
                'error' => $tenant->status === 'failed' ? ['message' => 'The latest provisioning attempt did not complete.'] : null,
                'terminal' => in_array($tenant->status, ['active', 'inactive', 'failed'], true),
            ])->values()->all(),
        ];
    @endphp

    <div class="mx-auto flex h-full min-h-0 max-w-7xl flex-col gap-4" x-data="provisioningPoller(@js($provisioningPolling))">
        <section id="tenant-management-header" class="workspace-hero shrink-0 overflow-hidden rounded-2xl bg-slate-950 px-5 py-5 text-white shadow-sm ring-1 ring-slate-900/10 sm:px-6">
            <div class="workspace-hero-grid grid gap-5 lg:grid-cols-[1.3fr_auto] lg:items-center">
                <div class="workspace-hero-copy">
                    <p class="workspace-mobile-redundant text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Platform Admin</p>
                    <h1 class="mt-2 text-2xl font-semibold tracking-tight sm:text-3xl">{{ request()->boolean('deleted') ? 'Deleted tenants' : 'Tenants' }}</h1>
                    <p class="workspace-mobile-redundant mt-2 max-w-2xl text-sm leading-6 text-slate-300">Find shops, check account status, and update tenant details.</p>
                </div>
                <div class="workspace-tenant-tools grid gap-3 lg:min-w-[440px]">
                    <div class="workspace-tenant-primary grid gap-3 sm:grid-cols-[1fr_auto] sm:items-center">
                        <div class="workspace-hero-stat rounded-xl bg-white/[0.06] px-4 py-3 ring-1 ring-white/10">
                            <p class="text-xs font-semibold uppercase leading-4 text-cyan-300">Visible Tenants</p>
                            <div class="mt-1 flex items-end justify-between gap-3">
                                <p class="text-2xl font-semibold leading-7 tabular-nums">{{ $tenants->total() }}</p>
                                <p class="pb-1 text-xs font-medium text-slate-300">{{ request()->boolean('deleted') ? 'Deleted tenants' : ($activeFilters ? 'Filtered' : 'All tenants') }}</p>
                            </div>
                        </div>
                        <button type="button"
                                x-data
                                @click="$dispatch('open-modal', 'tenant-create')"
                                class="inline-flex h-12 items-center justify-center gap-2 rounded-xl bg-gradient-to-b from-emerald-500 to-emerald-600 px-4 text-sm font-semibold text-white shadow-sm shadow-emerald-900/10 transition hover:from-emerald-600 hover:to-emerald-700 focus:outline-none focus:ring-4 focus:ring-emerald-600/20">
                            <i class="fas fa-plus"></i>
                            New Tenant
                        </button>
                    </div>

                    <div class="workspace-tenant-sortbar flex flex-wrap items-center justify-end gap-2 rounded-2xl border border-white/10 bg-white/[0.06] p-2 shadow-sm backdrop-blur">
                        <form method="GET" action="{{ route('admin.tenants.index') }}" class="min-w-[180px] flex-1 sm:flex-none">
                            @if (request()->boolean('deleted'))
                                <input type="hidden" name="deleted" value="1">
                            @endif
                            @if (request('q'))
                                <input type="hidden" name="q" value="{{ request('q') }}">
                            @endif
                            @if (request('status'))
                                <input type="hidden" name="status" value="{{ request('status') }}">
                            @endif
                            <label for="tenant-sort-quick" class="sr-only">Sort tenants</label>
                            <select id="tenant-sort-quick" name="sort" onchange="this.form.submit()" class="h-10 w-full rounded-xl border border-white/10 bg-slate-950/60 px-3 text-sm font-semibold text-white shadow-sm transition focus:border-cyan-300 focus:outline-none focus:ring-4 focus:ring-cyan-300/10">
                                @foreach ($sortLabels as $value => $label)
                                    <option value="{{ $value }}" {{ $sort === $value ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </form>

                        @if ($activeFilters)
                            <a href="{{ route('admin.tenants.index') }}" class="inline-flex h-10 items-center justify-center rounded-xl border border-white/10 px-3 text-sm font-semibold text-slate-200 transition hover:bg-white/10 hover:text-white">
                                Clear
                            </a>
                        @endif

                        <button type="button"
                                x-data
                                @click="$dispatch('open-modal', 'tenant-filter')"
                                class="relative inline-flex h-10 w-10 items-center justify-center rounded-xl border border-white/10 bg-slate-950/60 text-cyan-200 shadow-sm transition hover:bg-white/10 hover:text-white focus:outline-none focus:ring-4 focus:ring-cyan-300/10"
                                aria-label="Open tenant filters"
                                title="Filter tenants">
                            <i class="fas fa-filter text-sm"></i>
                            @if ($activeFilters)
                                <span class="absolute -right-1 -top-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-emerald-500 px-1 text-[10px] font-bold text-white">{{ $activeFilters }}</span>
                            @endif
                        </button>
                    </div>
                </div>
            </div>
        </section>

        <div class="flex shrink-0 flex-wrap items-center gap-3">
                <form method="GET" action="{{ route('admin.tenants.index') }}" role="search" class="flex min-w-0 flex-1 basis-64 items-center gap-2">
                    <input type="hidden" name="sort" value="{{ $sort }}">
                    @if (request('status'))<input type="hidden" name="status" value="{{ request('status') }}">@endif
                    @if (request()->boolean('deleted'))<input type="hidden" name="deleted" value="1">@endif
                    <label for="tenant-search" class="sr-only">Search tenants</label>
                    <input id="tenant-search" type="search" name="q" maxlength="150" value="{{ request('q') }}" placeholder="Search shop, owner, email or tenant ID" class="h-11 min-w-0 flex-1 rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-950 placeholder:text-slate-500 focus:border-cyan-300 focus:outline-none focus:ring-2 focus:ring-cyan-300">
                    <button type="submit" class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700" aria-label="Search tenants" title="Search tenants"><i class="fas fa-search" aria-hidden="true"></i></button>
                </form>
                <a href="{{ route('admin.tenants.index', request()->boolean('deleted') ? [] : ['deleted' => 1]) }}" class="inline-flex min-h-11 items-center gap-2 rounded-lg px-3 text-sm font-semibold text-teal-700 underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">{{ request()->boolean('deleted') ? 'Back to tenants' : 'Deleted tenants' }}</a>
            </div>

        @error('tenant_delete')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @error('tenant_activation')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror

        <div class="workspace-panel flex shrink-0 items-center justify-between gap-3 px-4 py-2 text-xs text-slate-600" x-bind:aria-busy="inFlight.toString()">
            <span x-text="freshnessText()">Provisioning status loaded with this page.</span>
            <button type="button" @click="requestNow(true)" :disabled="inFlight || !online" :aria-busy="inFlight.toString()" aria-label="Refresh tenant status" title="Refresh tenant status" class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-slate-200 text-teal-700 hover:bg-slate-50 hover:text-teal-900 disabled:opacity-50"><x-lucide name="refresh-cw" class="h-4 w-4" aria-hidden="true" /></button>
        </div>

        <x-active-filters :clear-url="route('admin.tenants.index')" />
        <section class="workspace-panel flex min-h-0 flex-1 flex-col overflow-hidden">
            <div class="min-h-0 flex-1 overflow-auto focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700" role="region" aria-label="Tenant list" tabindex="0">
                <table class="table-soft w-full min-w-[980px]">
                    <thead class="sticky top-0 z-10 border-b border-slate-200 bg-slate-50 text-slate-600">
                        <tr>
                            <th>Business Name</th>
                            <th>Tier</th>
                            <th>Tenant ID</th>
                            <th>Owner Name</th>
                            <th>Email Address</th>
                            <th>Contact Number</th>
                            <th>Status</th>
                            <th>Date Created</th>
                            <th class="w-20">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($tenants as $tenant)
                            <tr>
                                <td class="font-semibold text-slate-950">
                                    @if ($tenant->trashed())
                                        {{ $tenant->shop_name }}
                                    @else
                                        <a href="{{ route('admin.tenants.show', $tenant) }}" class="inline-flex min-h-11 items-center text-teal-700 underline underline-offset-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">{{ $tenant->shop_name }}</a>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap font-semibold text-slate-950">{{ $tenant->effectiveSubscriptionTier()->label() }}</td>
                                <td class="font-medium text-slate-700">{{ $tenant->id }}</td>
                                <td class="text-slate-600">{{ $tenant->owner_name }}</td>
                                <td class="text-slate-600">{{ $tenant->email }}</td>
                                <td class="text-slate-600">{{ $tenant->phone_number ?? 'N/A' }}</td>
                                <td>
                                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                                        x-bind:class='statusClassMap(tenant(@json((string) $tenant->getTenantKey())).status)'
                                        x-text='statusLabel(tenant(@json((string) $tenant->getTenantKey())).status)'>{{ ucfirst($tenant->status) }}</span>
                                    <p class="mt-1 max-w-48 text-xs text-slate-500" x-text='stageText(tenant(@json((string) $tenant->getTenantKey())))'></p>
                                    <p class="mt-1 max-w-48 text-xs text-red-600" x-text='errorText(tenant(@json((string) $tenant->getTenantKey())))'></p>
                                </td>
                                <td class="text-slate-600">{{ $tenant->created_at->format('M d, Y') }}</td>
                                <td>
                                    @if ($tenant->trashed())
                                        <form method="POST" action="{{ route('admin.tenants.restore', $tenant) }}">
                                            @csrf
                                            <button type="submit" class="btn-secondary" aria-label="Restore {{ $tenant->shop_name }}">Restore</button>
                                        </form>
                                    @else
                                    <button type="button"
                                            x-data
                                            @click="$dispatch('open-modal', 'tenant-actions-{{ $tenant->id }}')"
                                            class="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-600 shadow-sm transition hover:border-cyan-200 hover:bg-cyan-50 hover:text-cyan-800 focus:outline-none focus:ring-4 focus:ring-cyan-500/10"
                                            aria-label="View details for {{ $tenant->shop_name }}"
                                            title="Tenant details">
                                        <i class="fas fa-ellipsis-h text-sm"></i>
                                    </button>

                                    <x-modal name="tenant-actions-{{ $tenant->id }}" maxWidth="2xl" labelledby="tenant-details-title-{{ $tenant->id }}">
                                        <article aria-labelledby="tenant-details-title-{{ $tenant->id }}">
                                            <header class="border-b border-slate-200 bg-slate-50 px-5 py-5 sm:px-6">
                                                <div class="flex items-start justify-between gap-4">
                                                    <div class="flex min-w-0 items-center gap-3">
                                                        <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-slate-950 text-cyan-300 shadow-sm">
                                                            <i class="fas fa-store text-base"></i>
                                                        </div>
                                                        <div class="min-w-0">
                                                            <div class="flex flex-wrap items-center gap-2">
                                                                <h3 id="tenant-details-title-{{ $tenant->id }}" class="truncate text-lg font-semibold text-slate-950">{{ $tenant->shop_name }}</h3>
                                                                <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                                                                    x-bind:class='statusClassMap(tenant(@json((string) $tenant->getTenantKey())).status)'
                                                                    x-text='statusLabel(tenant(@json((string) $tenant->getTenantKey())).status)'>{{ ucfirst($tenant->status) }}</span>
                                                            </div>
                                                            <p class="mt-1 truncate text-sm text-slate-500">Shop and account details</p>
                                                        </div>
                                                    </div>
                                                    <button type="button"
                                                            x-data
                                                            @click="$dispatch('close-modal', 'tenant-actions-{{ $tenant->id }}')"
                                                            class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl text-slate-400 transition hover:bg-white hover:text-slate-700 focus:outline-none focus:ring-4 focus:ring-cyan-500/10"
                                                            aria-label="Close tenant details">
                                                        <i class="fas fa-times text-sm"></i>
                                                    </button>
                                                </div>
                                            </header>

                                            <div class="max-h-[62vh] overflow-y-auto px-5 py-5 sm:px-6">
                                                <div class="grid gap-5 md:grid-cols-2">
                                                    <section>
                                                        <div class="mb-3 flex items-center gap-2">
                                                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-cyan-50 text-cyan-700"><i class="fas fa-building text-xs"></i></span>
                                                            <h4 class="text-sm font-semibold text-slate-950">Business information</h4>
                                                        </div>
                                                        <dl class="divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white px-4">
                                                            <div class="grid gap-1 py-3 sm:grid-cols-[120px_1fr] sm:gap-3">
                                                                <dt class="text-xs font-medium text-slate-500">Owner</dt>
                                                                <dd class="break-words text-sm font-medium text-slate-900">{{ $tenant->owner_name }}</dd>
                                                            </div>
                                                            <div class="grid gap-1 py-3 sm:grid-cols-[120px_1fr] sm:gap-3">
                                                                <dt class="text-xs font-medium text-slate-500">Email</dt>
                                                                <dd class="break-all text-sm text-slate-900">{{ $tenant->email }}</dd>
                                                            </div>
                                                            <div class="grid gap-1 py-3 sm:grid-cols-[120px_1fr] sm:gap-3">
                                                                <dt class="text-xs font-medium text-slate-500">Contact number</dt>
                                                                <dd class="break-words text-sm text-slate-900">{{ $tenant->phone_number ?? 'Not provided' }}</dd>
                                                            </div>
                                                            <div class="grid gap-1 py-3 sm:grid-cols-[120px_1fr] sm:gap-3">
                                                                <dt class="text-xs font-medium text-slate-500">Address</dt>
                                                                <dd class="break-words text-sm text-slate-900">{{ $tenant->business_address ?? 'Not provided' }}</dd>
                                                            </div>
                                                        </dl>
                                                    </section>

                                                    <section>
                                                        <div class="mb-3 flex items-center gap-2">
                                                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-50 text-emerald-700"><i class="fas fa-shield-alt text-xs"></i></span>
                                                            <h4 class="text-sm font-semibold text-slate-950">Account access</h4>
                                                        </div>
                                                        <dl class="divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white px-4">
                                                            <div class="grid gap-1 py-3 sm:grid-cols-[100px_1fr] sm:gap-3">
                                                                <dt class="text-xs font-medium text-slate-500">Tenant ID</dt>
                                                                <dd class="break-all font-mono text-xs text-slate-900">{{ $tenant->id }}</dd>
                                                            </div>
                                                            <div class="grid gap-1 py-3 sm:grid-cols-[100px_1fr] sm:gap-3">
                                                                <dt class="text-xs font-medium text-slate-500">Domain</dt>
                                                                <dd class="break-all text-sm text-slate-900">{{ $tenant->domains->first()?->domain ?? 'Not assigned' }}</dd>
                                                            </div>
                                                            <div class="grid gap-1 py-3 sm:grid-cols-[100px_1fr] sm:gap-3">
                                                                <dt class="text-xs font-medium text-slate-500">Created</dt>
                                                                <dd class="text-sm text-slate-900">{{ $tenant->created_at->format('M d, Y \a\t g:i A') }}</dd>
                                                            </div>
                                                        </dl>
                                                    </section>
                                                </div>

                                                <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm">
                                                    <p class="font-medium text-slate-900" x-text='statusHeading(tenant(@json((string) $tenant->getTenantKey())))'>{{ ucfirst($tenant->status) }}</p>
                                                    <p class="mt-1 text-slate-600" x-text='statusSummary(tenant(@json((string) $tenant->getTenantKey())))'></p>
                                                    <p class="mt-1 text-blue-700" x-text='stageText(tenant(@json((string) $tenant->getTenantKey())))'></p>
                                                    <p class="mt-1 text-red-700" x-text='errorText(tenant(@json((string) $tenant->getTenantKey())))'></p>
                                                </div>
                                            </div>

                                            <footer class="flex flex-col-reverse gap-2 border-t border-slate-200 bg-white px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                                                <a href="{{ route('admin.tenants.show', $tenant) }}" class="inline-flex items-center justify-center gap-2 rounded-xl px-3 py-2.5 text-sm font-semibold text-slate-600 transition hover:bg-slate-100 hover:text-slate-950">
                                                    <i class="fas fa-external-link-alt text-xs"></i>
                                                            View tenant details
                                                </a>
                                                <div class="flex flex-wrap gap-2">
                                                    @if ($tenant->status === 'inactive')
                                                        <button type="button" x-data x-show='tenant(@json((string) $tenant->getTenantKey())).status === "inactive"' @click="$dispatch('close-modal', 'tenant-actions-{{ $tenant->id }}'); $nextTick(() => $dispatch('tenant-delete', @js(['name' => $tenant->shop_name, 'url' => route('admin.tenants.archive', $tenant)])))" class="btn-danger"><i class="fas fa-trash-alt" aria-hidden="true"></i> Delete tenant</button>
                                                    @endif
                                                    <button type="button" x-data x-cloak
                                                            x-show='tenant(@json((string) $tenant->getTenantKey())).status === "inactive"'
                                                            @click="$dispatch('close-modal', 'tenant-actions-{{ $tenant->id }}'); $nextTick(() => $dispatch('tenant-access', @js(['name' => $tenant->shop_name, 'url' => route('admin.tenants.activate', $tenant), 'action' => 'activate'])))"
                                                            class="btn-primary">
                                                        <x-lucide name="circle-check" class="h-4 w-4" aria-hidden="true" />
                                                        Activate tenant
                                                    </button>
                                                    <button type="button" x-data x-cloak
                                                            x-show='tenant(@json((string) $tenant->getTenantKey())).status !== "inactive"'
                                                            @click="$dispatch('close-modal', 'tenant-actions-{{ $tenant->id }}'); $nextTick(() => $dispatch('tenant-access', @js(['name' => $tenant->shop_name, 'url' => route('admin.tenants.destroy', $tenant), 'action' => 'deactivate'])))"
                                                            class="btn-secondary border-red-200 text-red-700 hover:bg-red-50">
                                                        <x-lucide name="lock-keyhole" class="h-4 w-4" aria-hidden="true" />
                                                        Deactivate tenant
                                                    </button>
                                                    <a href="{{ route('admin.tenants.edit', $tenant) }}" class="inline-flex items-center justify-center gap-2 rounded-xl bg-slate-950 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-slate-800 focus:outline-none focus:ring-4 focus:ring-slate-950/15">
                                                        <i class="fas fa-pen text-xs"></i>
                                                        Edit tenant
                                                    </a>
                                                </div>
                                            </footer>
                                        </article>
                                    </x-modal>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="py-10 text-center text-slate-500">No tenants found. <button type="button" x-data @click="$dispatch('open-modal', 'tenant-create')" class="font-semibold text-cyan-700 hover:underline">Create one</button>.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($tenants->hasPages())
                <div class="shrink-0 border-t border-slate-100 bg-white px-4 py-3">
                    {{ $tenants->links() }}
                </div>
            @endif
        </section>
    </div>

    <x-tenant-access-confirmation />

    <div x-data="{ tenantDelete: { name: '', url: '' } }" @tenant-delete.window="tenantDelete = $event.detail; $dispatch('open-modal', 'tenant-delete-confirm')">
        <x-modal name="tenant-delete-confirm" maxWidth="md" labelledby="tenant-delete-title">
            <form method="POST" :action="tenantDelete.url" class="p-6">
                @csrf
                @method('DELETE')
                <h2 id="tenant-delete-title" class="pr-8 text-xl font-semibold text-slate-950">Delete tenant?</h2>
                <p class="mt-4 break-words text-sm text-slate-700">Delete <strong x-text="tenantDelete.name"></strong> from the tenant list and revoke access?</p>
                <p class="mt-2 text-sm leading-6 text-slate-600">Its database and activity history will be retained. You can restore it from Deleted tenants.</p>
                <div class="mt-6 flex flex-wrap justify-end gap-3">
                    <button type="button" class="btn-secondary" @click="$dispatch('close-modal', 'tenant-delete-confirm')" data-modal-primary autofocus>Cancel</button>
                    <button type="submit" class="btn-danger">Delete tenant</button>
                </div>
            </form>
        </x-modal>
    </div>

    <x-modal name="tenant-create" maxWidth="2xl" :show="$errors->any() && ! $errors->has('tenant_delete') && ! $errors->has('tenant_activation')" focusable>
        <form method="POST" action="{{ route('admin.tenants.store') }}" class="max-h-[86vh] overflow-y-auto p-6">
            @csrf

            <div class="flex items-start justify-between gap-4">
                <div class="flex items-center gap-3">
                    <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-slate-950 text-cyan-300 shadow-sm">
                        <i class="fas fa-store text-base"></i>
                    </div>
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.14em] text-emerald-700">Tenant Onboarding</p>
                        <h2 class="mt-1 text-xl font-semibold text-slate-950">Create tenant</h2>
                        <p class="mt-1 text-sm leading-6 text-slate-500">Add a shop and its owner account.</p>
                    </div>
                </div>
                <button type="button" x-data @click="$dispatch('close-modal', 'tenant-create')" class="inline-flex h-9 w-9 items-center justify-center rounded-xl text-slate-400 transition hover:bg-slate-100 hover:text-slate-700" aria-label="Close create tenant modal">
                    <i class="fas fa-times text-sm"></i>
                </button>
            </div>

            <div class="mt-6">
                <x-form-errors />
            </div>

            <div class="mt-6 grid gap-4 md:grid-cols-2">
                <div class="md:col-span-2">
                    <x-input-label for="shop_name" value="Business name" />
                    <x-text-input id="shop_name" name="shop_name" value="{{ old('shop_name') }}" class="mt-2 block w-full" placeholder="e.g., TechRepair Shop" required />
                    <x-input-error :messages="$errors->get('shop_name')" class="mt-2" />
                </div>

                <div class="md:col-span-2">
                    <x-input-label for="business_address" value="Business address" />
                    <x-text-input id="business_address" name="business_address" value="{{ old('business_address') }}" class="mt-2 block w-full" placeholder="123 Main St, Makati City" />
                    <x-input-error :messages="$errors->get('business_address')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="owner_name" value="Owner name" />
                    <x-text-input id="owner_name" name="owner_name" value="{{ old('owner_name') }}" class="mt-2 block w-full" placeholder="Full name of shop owner" required />
                    <x-input-error :messages="$errors->get('owner_name')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="email" value="Email address" />
                    <x-text-input id="email" name="email" type="email" value="{{ old('email') }}" class="mt-2 block w-full" placeholder="owner@example.com" required />
                    <x-input-error :messages="$errors->get('email')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="phone_number" value="Contact number" />
                    <x-text-input id="phone_number" name="phone_number" type="tel" inputmode="numeric" maxlength="11" pattern="09[0-9]{9}" data-mobile-number value="{{ old('phone_number') }}" class="mt-2 block w-full" placeholder="09171234567" required />
                    <x-input-error :messages="$errors->get('phone_number')" class="mt-2" />
                </div>


                <div>
                    <x-input-label for="password" value="Password" />
                    <x-text-input id="password" name="password" type="password" class="mt-2 block w-full" placeholder="Enter password" required />
                    <x-input-error :messages="$errors->get('password')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="status" value="Status" />
                    <select id="status" name="status" required class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm font-medium text-slate-950 shadow-sm transition focus:border-emerald-500 focus:outline-none focus:ring-4 focus:ring-emerald-500/10">
                        <option value="active" {{ old('status', 'active') === 'active' ? 'selected' : '' }}>Active</option>
                        <option value="inactive" {{ old('status', 'active') === 'inactive' ? 'selected' : '' }}>Inactive</option>
                    </select>
                    <x-input-error :messages="$errors->get('status')" class="mt-2" />
                </div>
            </div>

            <div class="mt-5"><x-tenant-tier-select value="starter" /></div>

            <div class="mt-6 flex items-center justify-end gap-3 border-t border-slate-100 pt-5">
                <button type="button" x-data @click="$dispatch('close-modal', 'tenant-create')" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-600 transition hover:bg-slate-100 hover:text-slate-950">Cancel</button>
                <x-primary-button>
                    <i class="fas fa-save"></i>
                    Create tenant
                </x-primary-button>
            </div>
        </form>
    </x-modal>
    <x-modal name="tenant-filter" maxWidth="lg" focusable>
        <form method="GET" action="{{ route('admin.tenants.index') }}" class="p-6">
            @if (request()->boolean('deleted'))<input type="hidden" name="deleted" value="1">@endif
            <div class="flex items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-emerald-700">Tenant Filters</p>
                    <h2 class="mt-1 text-xl font-semibold text-slate-950">Filter tenants</h2>
                    <p class="mt-2 text-sm leading-6 text-slate-500">Search by shop name, filter by status, or change the sort order.</p>
                </div>
                <button type="button" x-data @click="$dispatch('close-modal', 'tenant-filter')" class="inline-flex h-9 w-9 items-center justify-center rounded-xl text-slate-400 transition hover:bg-slate-100 hover:text-slate-700" aria-label="Close filter modal">
                    <i class="fas fa-times text-sm"></i>
                </button>
            </div>

            <div class="mt-6 grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-input-label for="q" value="Business name" />
                    <x-text-input id="q" name="q" value="{{ request('q') }}" class="mt-2 block w-full" type="search" placeholder="Search business name" />
                </div>
                <div>
                    <x-input-label for="status" value="Status" />
                    <select id="status" name="status" class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm font-medium text-slate-950 shadow-sm transition focus:border-emerald-500 focus:outline-none focus:ring-4 focus:ring-emerald-500/10">
                        <option value="">All statuses</option>
                        <option value="active" {{ request('status') === 'active' ? 'selected' : '' }}>Active</option>
                        <option value="inactive" {{ request('status') === 'inactive' ? 'selected' : '' }}>Inactive</option>
                        <option value="pending" {{ request('status') === 'pending' ? 'selected' : '' }}>Pending</option>
                        <option value="provisioning" {{ request('status') === 'provisioning' ? 'selected' : '' }}>Provisioning</option>
                        <option value="failed" {{ request('status') === 'failed' ? 'selected' : '' }}>Failed</option>
                    </select>
                </div>
                <div>
                    <x-input-label for="sort" value="Sort by" />
                    <select id="sort" name="sort" class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm font-medium text-slate-950 shadow-sm transition focus:border-emerald-500 focus:outline-none focus:ring-4 focus:ring-emerald-500/10">
                        @foreach ($sortLabels as $value => $label)
                            <option value="{{ $value }}" {{ $sort === $value ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="mt-6 flex items-center justify-end gap-3 border-t border-slate-100 pt-5">
                <a href="{{ route('admin.tenants.index') }}" class="inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-600 transition hover:bg-slate-100 hover:text-slate-950">Reset</a>
                <x-primary-button>
                    Apply filters
                </x-primary-button>
            </div>
        </form>
    </x-modal>
</x-layouts.super-admin>
