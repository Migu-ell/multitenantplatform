@php
    $sortOptions = [
        'newest' => 'Newest first',
        'oldest' => 'Oldest first',
        'name_asc' => 'Business name A-Z',
        'name_desc' => 'Business name Z-A',
        'status' => 'Status',
    ];
    $statusOptions = [
        'active' => 'Active',
        'inactive' => 'Inactive',
        'pending' => 'Pending',
        'provisioning' => 'Provisioning',
        'failed' => 'Failed',
    ];
    $sort = array_key_exists((string) ($sort ?? request('sort', 'newest')), $sortOptions)
        ? (string) ($sort ?? request('sort', 'newest'))
        : 'newest';
    $activeFilters = collect([
        request('q'),
        request('status'),
        $sort !== 'newest' ? $sort : null,
    ])->filter()->count();
    $statusLabel = static fn (string $status): string => match ($status) {
        'active' => 'Active',
        'inactive' => 'Inactive',
        'pending' => 'Pending',
        'provisioning' => 'Provisioning',
        'failed' => 'Failed',
        default => \Illuminate\Support\Str::headline($status),
    };
    $statusSummary = static fn (string $status): string => match ($status) {
        'active' => 'Provisioning is verified and workspace access is available.',
        'inactive' => 'The tenant database is retained, but workspace access is inactive.',
        'pending' => 'Workspace access remains unavailable until a worker begins provisioning.',
        'provisioning' => 'Workspace access remains unavailable until verification completes.',
        'failed' => 'Workspace access remains unavailable until provisioning is repaired.',
        default => 'Workspace status is unavailable.',
    };
    $initialStageText = static fn (string $status): ?string => $status === 'pending'
        ? 'Current stage: Waiting for a worker.'
        : null;
    $initialErrorText = static fn (string $status): ?string => $status === 'failed'
        ? 'The latest provisioning attempt did not complete.'
        : null;
    $provisioningPolling = [
        'endpoint' => route('admin.tenants.provisioning-snapshot'),
        'initialUpdatedAt' => now()->toISOString(),
        'intervalMs' => 3000,
        'staleAfterMs' => 15000,
        'tenants' => $tenants->take(50)->map(static fn ($tenant): array => [
            'id' => (string) $tenant->getTenantKey(),
            'name' => (string) $tenant->shop_name,
            'status' => (string) $tenant->status,
            'requested_status' => $tenant->requested_status === null
                ? null
                : (string) $tenant->requested_status,
            'attempt_state' => $tenant->status === 'pending' ? 'pending' : null,
            'current_stage' => $tenant->status === 'pending' ? 'pending' : null,
            'error' => $tenant->status === 'failed'
                ? ['message' => 'The latest provisioning attempt did not complete.']
                : null,
            'terminal' => in_array($tenant->status, ['active', 'inactive', 'failed'], true),
        ])->values()->all(),
    ];
@endphp

<x-layouts.super-admin title="Tenant management">
    <div
        class="page-shell min-w-0"
        x-data='provisioningPoller(@js($provisioningPolling))'
    >
        <header class="flex flex-col gap-4 border-b border-divider pb-5 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="page-heading">Tenant management</h1>
                <p class="page-subheading">
                    Create and manage the shop workspaces connected to MAGJP.
                </p>
            </div>

            <x-button href="{{ route('admin.tenants.create') }}">
                <x-lucide name="building-2" class="h-5 w-5" />
                New tenant
            </x-button>
        </header>

        <section class="surface-panel p-4 sm:p-5" aria-labelledby="tenant-filters-heading">
            <div class="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2 id="tenant-filters-heading" class="section-heading">Find a tenant</h2>
                    <p class="section-description">Search by business name, filter by workspace state, or change the list order.</p>
                </div>
                @if ($activeFilters > 0)
                    <p class="text-app-body-sm text-ink-muted">{{ $activeFilters }} filter{{ $activeFilters === 1 ? '' : 's' }} applied</p>
                @endif
            </div>

            <form method="GET" action="{{ route('admin.tenants.index') }}" class="mt-5 grid gap-x-4 md:grid-cols-2 lg:grid-cols-[minmax(16rem,1fr)_13rem_13rem_auto] lg:items-end">
                <x-input
                    label="Business name"
                    name="q"
                    type="search"
                    :value="request('q')"
                    placeholder="Search business name"
                />

                <x-select
                    label="Status"
                    name="status"
                    :value="request('status')"
                    :options="$statusOptions"
                    placeholder="All statuses"
                />

                <x-select
                    label="Sort by"
                    name="sort"
                    :value="$sort"
                    :options="$sortOptions"
                    placeholder="Choose an order"
                />

                <div class="mb-4 flex flex-wrap gap-2 lg:justify-end">
                    @if ($activeFilters > 0)
                        <a href="{{ route('admin.tenants.index') }}" class="btn-secondary">Reset</a>
                    @endif
                    <button type="submit" class="btn-primary">Apply filters</button>
                </div>
            </form>
        </section>

        <div class="flex flex-wrap items-center justify-between gap-2 text-app-body-sm text-ink-muted">
            <p>
                @if ($tenants->total() > 0)
                    Showing {{ $tenants->firstItem() }} to {{ $tenants->lastItem() }} of {{ $tenants->total() }} tenants
                @else
                    No tenants to show
                @endif
            </p>
            @if (request('status'))
                <p>Filtered to <span class="font-semibold text-ink">{{ $statusLabel((string) request('status')) }}</span></p>
            @endif
        </div>

        @unless ($tenants->isEmpty())
            <section
                class="surface-inset flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
                aria-label="Provisioning status updates"
                x-bind:aria-busy="inFlight.toString()"
            >
                <div>
                    <p class="text-app-label text-ink">Provisioning status</p>
                    <p class="mt-0.5 text-app-body-sm text-ink-muted" x-text="freshnessText()">
                        Status loaded with this page.
                    </p>
                </div>
                <button
                    type="button"
                    class="btn-secondary shrink-0"
                    x-on:click="requestNow(true)"
                    x-bind:disabled="inFlight || !online"
                >
                    <x-lucide name="refresh-cw" class="h-5 w-5" x-bind:class="{ 'animate-spin': inFlight }" />
                    <span x-text="inFlight ? 'Refreshing status' : 'Refresh status'">Refresh status</span>
                </button>
            </section>
            <p class="sr-only" aria-live="polite" aria-atomic="true" x-text="announcement"></p>
            <noscript>
                <p class="alert alert-info">Refresh this page to check for provisioning status changes.</p>
            </noscript>
        @endunless

        @if ($tenants->isEmpty())
            <section class="empty-state" aria-labelledby="tenant-empty-heading">
                <h2 id="tenant-empty-heading" class="empty-state-title">No tenants found</h2>
                <p class="empty-state-copy">
                    {{ $activeFilters > 0 ? 'Change or reset the filters to see other tenant workspaces.' : 'Create the first tenant workspace to begin provisioning.' }}
                </p>
                <div class="mt-5 flex flex-wrap justify-center gap-2">
                    @if ($activeFilters > 0)
                        <a href="{{ route('admin.tenants.index') }}" class="btn-secondary">Reset filters</a>
                    @endif
                    <a href="{{ route('admin.tenants.create') }}" class="btn-primary">Create tenant</a>
                </div>
            </section>
        @else
            <section class="space-y-3 md:hidden" aria-label="Tenants">
                @foreach ($tenants as $tenant)
                    <article class="surface-panel overflow-hidden" aria-labelledby="tenant-card-title-{{ $loop->iteration }}">
                        <div class="p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <h2 id="tenant-card-title-{{ $loop->iteration }}" class="text-app-title break-words text-ink">
                                        {{ $tenant->shop_name }}
                                    </h2>
                                    <p class="mt-1 break-all text-app-body-sm text-ink-muted">{{ $tenant->id }}</p>
                                </div>
                                <x-badge
                                    :status="$tenant->status"
                                    x-bind:class='statusClassMap(tenant(@js((string) $tenant->getTenantKey())).status)'
                                    x-text='statusLabel(tenant(@js((string) $tenant->getTenantKey())).status)'
                                >
                                    {{ $statusLabel((string) $tenant->status) }}
                                </x-badge>
                            </div>

                            <p
                                class="mt-3 text-app-body-sm text-ink-muted"
                                x-text='statusSummary(tenant(@js((string) $tenant->getTenantKey())))'
                            >
                                {{ $statusSummary((string) $tenant->status) }}
                            </p>
                            <p
                                class="mt-1 text-app-body-sm font-medium text-info"
                                @if ($initialStageText((string) $tenant->status) === null) hidden @endif
                                x-bind:hidden='!stageText(tenant(@js((string) $tenant->getTenantKey())))'
                                x-text='stageText(tenant(@js((string) $tenant->getTenantKey())))'
                            >
                                {{ $initialStageText((string) $tenant->status) }}
                            </p>
                            <p
                                class="mt-1 text-app-body-sm font-medium text-danger"
                                @if ($initialErrorText((string) $tenant->status) === null) hidden @endif
                                x-bind:hidden='!errorText(tenant(@js((string) $tenant->getTenantKey())))'
                                x-text='errorText(tenant(@js((string) $tenant->getTenantKey())))'
                            >
                                {{ $initialErrorText((string) $tenant->status) }}
                            </p>

                            <dl class="mt-4 grid gap-3 text-app-body-sm">
                                <div>
                                    <dt class="font-semibold text-ink">Owner</dt>
                                    <dd class="mt-0.5 text-ink-muted">{{ $tenant->owner_name }}</dd>
                                </div>
                                <div>
                                    <dt class="font-semibold text-ink">Contact</dt>
                                    <dd class="mt-0.5 break-words text-ink-muted">
                                        {{ $tenant->email }}
                                        @if ($tenant->phone_number)
                                            <span class="block">{{ $tenant->phone_number }}</span>
                                        @endif
                                    </dd>
                                </div>
                                <div>
                                    <dt class="font-semibold text-ink">Created</dt>
                                    <dd class="mt-0.5 tabular-data text-ink-muted">{{ $tenant->created_at->format('M j, Y') }}</dd>
                                </div>
                            </dl>
                        </div>

                        <div class="flex flex-wrap gap-2 border-t border-divider bg-surface-subtle p-3">
                            <a href="{{ route('admin.tenants.show', $tenant) }}" class="action-link flex-1">View</a>
                            <a href="{{ route('admin.tenants.edit', $tenant) }}" class="action-link flex-1">Edit</a>
                            @if ($tenant->status === 'failed')
                                <button
                                    type="button"
                                    class="action-link border-warning/60 text-warning hover:bg-warning-soft"
                                    x-data
                                    x-on:click="$dispatch('open-modal', 'repair-tenant-{{ $tenant->getKey() }}')"
                                >
                                    Repair
                                </button>
                            @endif
                            @if ($tenant->status !== 'inactive')
                                <button
                                    type="button"
                                    class="action-link-danger"
                                    x-data
                                    x-on:click="$dispatch('open-modal', 'deactivate-tenant-{{ $tenant->getKey() }}')"
                                >
                                    Deactivate
                                </button>
                            @endif
                        </div>
                    </article>
                @endforeach
            </section>

            <section class="surface-panel hidden overflow-hidden md:block lg:hidden" aria-label="Tenants">
                <ul class="divide-y divide-divider">
                    @foreach ($tenants as $tenant)
                        <li class="grid gap-4 p-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h2 class="text-app-title break-words text-ink">{{ $tenant->shop_name }}</h2>
                                    <x-badge
                                        :status="$tenant->status"
                                        x-bind:class='statusClassMap(tenant(@js((string) $tenant->getTenantKey())).status)'
                                        x-text='statusLabel(tenant(@js((string) $tenant->getTenantKey())).status)'
                                    >
                                        {{ $statusLabel((string) $tenant->status) }}
                                    </x-badge>
                                </div>
                                <p class="mt-1 break-words text-app-body-sm text-ink-muted">
                                    {{ $tenant->owner_name }} · {{ $tenant->email }}
                                </p>
                                <p class="mt-1 break-all text-app-body-sm text-ink-muted">
                                    {{ $tenant->id }} · Created {{ $tenant->created_at->format('M j, Y') }}
                                </p>
                                <p
                                    class="mt-2 text-app-body-sm text-ink-muted"
                                    x-text='statusSummary(tenant(@js((string) $tenant->getTenantKey())))'
                                >
                                    {{ $statusSummary((string) $tenant->status) }}
                                </p>
                                <p
                                    class="mt-1 text-app-body-sm font-medium text-info"
                                    @if ($initialStageText((string) $tenant->status) === null) hidden @endif
                                    x-bind:hidden='!stageText(tenant(@js((string) $tenant->getTenantKey())))'
                                    x-text='stageText(tenant(@js((string) $tenant->getTenantKey())))'
                                >
                                    {{ $initialStageText((string) $tenant->status) }}
                                </p>
                                <p
                                    class="mt-1 text-app-body-sm font-medium text-danger"
                                    @if ($initialErrorText((string) $tenant->status) === null) hidden @endif
                                    x-bind:hidden='!errorText(tenant(@js((string) $tenant->getTenantKey())))'
                                    x-text='errorText(tenant(@js((string) $tenant->getTenantKey())))'
                                >
                                    {{ $initialErrorText((string) $tenant->status) }}
                                </p>
                            </div>

                            <div class="flex flex-wrap gap-2 sm:max-w-[19rem] sm:justify-end">
                                <a href="{{ route('admin.tenants.show', $tenant) }}" class="action-link">View</a>
                                <a href="{{ route('admin.tenants.edit', $tenant) }}" class="action-link">Edit</a>
                                @if ($tenant->status === 'failed')
                                    <button
                                        type="button"
                                        class="action-link border-warning/60 text-warning hover:bg-warning-soft"
                                        x-data
                                        x-on:click="$dispatch('open-modal', 'repair-tenant-{{ $tenant->getKey() }}')"
                                    >
                                        Repair
                                    </button>
                                @endif
                                @if ($tenant->status !== 'inactive')
                                    <button
                                        type="button"
                                        class="action-link-danger"
                                        x-data
                                        x-on:click="$dispatch('open-modal', 'deactivate-tenant-{{ $tenant->getKey() }}')"
                                    >
                                        Deactivate
                                    </button>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="table-region hidden lg:block" aria-label="Tenants">
                <table class="table-soft min-w-[1180px]">
                    <thead>
                        <tr>
                            <th scope="col">Tenant ID</th>
                            <th scope="col">Business Name</th>
                            <th scope="col">Owner Name</th>
                            <th scope="col">Email Address</th>
                            <th scope="col">Contact Number</th>
                            <th scope="col">Status</th>
                            <th scope="col">Date Created</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($tenants as $tenant)
                            <tr>
                                <td class="max-w-44 break-all">{{ $tenant->id }}</td>
                                <td class="max-w-52 break-words font-semibold">{{ $tenant->shop_name }}</td>
                                <td class="max-w-44 break-words">{{ $tenant->owner_name }}</td>
                                <td class="max-w-56 break-all">{{ $tenant->email }}</td>
                                <td class="whitespace-nowrap">{{ $tenant->phone_number ?: 'Not provided' }}</td>
                                <td>
                                    <div class="max-w-52">
                                        <x-badge
                                            :status="$tenant->status"
                                            x-bind:class='statusClassMap(tenant(@js((string) $tenant->getTenantKey())).status)'
                                            x-text='statusLabel(tenant(@js((string) $tenant->getTenantKey())).status)'
                                        >
                                            {{ $statusLabel((string) $tenant->status) }}
                                        </x-badge>
                                        <p
                                            class="mt-1 text-app-body-sm text-ink-muted"
                                            x-text='statusSummary(tenant(@js((string) $tenant->getTenantKey())))'
                                        >
                                            {{ $statusSummary((string) $tenant->status) }}
                                        </p>
                                        <p
                                            class="mt-1 text-app-body-sm font-medium text-info"
                                            @if ($initialStageText((string) $tenant->status) === null) hidden @endif
                                            x-bind:hidden='!stageText(tenant(@js((string) $tenant->getTenantKey())))'
                                            x-text='stageText(tenant(@js((string) $tenant->getTenantKey())))'
                                        >
                                            {{ $initialStageText((string) $tenant->status) }}
                                        </p>
                                        <p
                                            class="mt-1 text-app-body-sm font-medium text-danger"
                                            @if ($initialErrorText((string) $tenant->status) === null) hidden @endif
                                            x-bind:hidden='!errorText(tenant(@js((string) $tenant->getTenantKey())))'
                                            x-text='errorText(tenant(@js((string) $tenant->getTenantKey())))'
                                        >
                                            {{ $initialErrorText((string) $tenant->status) }}
                                        </p>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap tabular-data">{{ $tenant->created_at->format('M j, Y') }}</td>
                                <td>
                                    <div class="flex flex-wrap gap-1">
                                        <a href="{{ route('admin.tenants.show', $tenant) }}" class="action-link">View</a>
                                        <a href="{{ route('admin.tenants.edit', $tenant) }}" class="action-link">Edit</a>
                                        @if ($tenant->status === 'failed')
                                            <button
                                                type="button"
                                                class="action-link border-warning/60 text-warning hover:bg-warning-soft"
                                                x-data
                                                x-on:click="$dispatch('open-modal', 'repair-tenant-{{ $tenant->getKey() }}')"
                                            >
                                                Repair
                                            </button>
                                        @endif
                                        @if ($tenant->status !== 'inactive')
                                            <button
                                                type="button"
                                                class="action-link-danger"
                                                x-data
                                                x-on:click="$dispatch('open-modal', 'deactivate-tenant-{{ $tenant->getKey() }}')"
                                            >
                                                Deactivate
                                            </button>
                                        @else
                                            <span class="inline-flex min-h-control items-center px-2 text-app-body-sm text-ink-muted">Already inactive</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif

        @if ($tenants->hasPages())
            <nav aria-label="Tenant list pages">
                {{ $tenants->links() }}
            </nav>
        @endif
    </div>

    @foreach ($tenants as $tenant)
        @if ($tenant->status === 'failed')
            <x-modal
                name="repair-tenant-{{ $tenant->getKey() }}"
                maxWidth="md"
                labelledby="repair-tenant-title-{{ $loop->iteration }}"
                :show="$errors->has('admin_password') && (string) old('repair_tenant_id') === (string) $tenant->getKey()"
                focusable
            >
                <form method="POST" action="{{ route('admin.tenants.repair', $tenant) }}" class="p-5 sm:p-6">
                    @csrf
                    <input type="hidden" name="repair_tenant_id" value="{{ $tenant->getKey() }}">

                    <div class="pr-10">
                        <h2 id="repair-tenant-title-{{ $loop->iteration }}" class="section-heading">
                            Repair {{ $tenant->shop_name }}
                        </h2>
                        <p class="section-description">
                            Retry this failed provisioning attempt from its safe checkpoint.
                        </p>
                    </div>

                    @if ($tenant->provisioning_error)
                        <div class="alert alert-danger mt-5">
                            <p class="font-semibold">Provisioning failed</p>
                            <p class="mt-1">The latest provisioning attempt did not complete.</p>
                        </div>
                    @endif

                    <p class="mt-5 text-app-body-sm text-ink-muted">
                        Enter a new temporary password for the shop administrator. MAGJP hashes it before the repair job is queued.
                    </p>

                    <div class="mt-5">
                        <x-input
                            label="Temporary shop admin password"
                            name="admin_password"
                            id="admin-password-{{ $loop->iteration }}"
                            type="password"
                            autocomplete="new-password"
                            minlength="8"
                            maxlength="255"
                            helper="Use at least 8 characters. Share it with the shop administrator through a secure channel."
                            required
                        />
                    </div>

                    <div class="mt-6 flex flex-col-reverse gap-2 border-t border-divider pt-4 sm:flex-row sm:justify-end">
                        <button
                            type="button"
                            class="btn-secondary"
                            x-on:click="$dispatch('close-modal', 'repair-tenant-{{ $tenant->getKey() }}')"
                        >
                            Cancel
                        </button>
                        <button type="submit" class="btn-primary">Queue repair</button>
                    </div>
                </form>
            </x-modal>
        @endif

        @if ($tenant->status !== 'inactive')
            <x-modal
                name="deactivate-tenant-{{ $tenant->getKey() }}"
                maxWidth="md"
                labelledby="deactivate-tenant-title-{{ $loop->iteration }}"
                :close-on-backdrop="false"
            >
                <div class="p-5 sm:p-6">
                    <div class="pr-10">
                        <h2 id="deactivate-tenant-title-{{ $loop->iteration }}" class="section-heading">
                            Deactivate {{ $tenant->shop_name }}?
                        </h2>
                        <p class="section-description">
                            Confirm the access change before continuing.
                        </p>
                    </div>

                    <div class="alert alert-danger mt-5">
                        <p>
                            Deactivating <strong>{{ $tenant->shop_name }}</strong> sets its workspace to Inactive. Tenant users lose access or remain unable to sign in. Its tenant database and existing data are retained.
                        </p>
                    </div>

                    <p class="mt-4 text-app-body-sm text-ink-muted">
                        This is not permanent deletion. The tenant can be reactivated later only after its readiness requirements pass.
                    </p>

                    <div class="mt-6 flex flex-col-reverse gap-2 border-t border-divider pt-4 sm:flex-row sm:justify-end">
                        <button
                            type="button"
                            class="btn-secondary"
                            x-on:click="$dispatch('close-modal', 'deactivate-tenant-{{ $tenant->getKey() }}')"
                        >
                            Cancel
                        </button>
                        <form action="{{ route('admin.tenants.destroy', $tenant) }}" method="POST">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn-danger w-full sm:w-auto">Deactivate tenant</button>
                        </form>
                    </div>
                </div>
            </x-modal>
        @endif
    @endforeach
</x-layouts.super-admin>
