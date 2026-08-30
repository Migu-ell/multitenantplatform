@php
    $tenantStatus = (string) $tenant->status;
    $tenantPollingId = (string) $tenant->getTenantKey();
    $statusLabel = match ($tenantStatus) {
        'active' => 'Active',
        'inactive' => 'Inactive',
        'pending' => 'Pending',
        'provisioning' => 'Provisioning',
        'failed' => 'Failed',
        default => \Illuminate\Support\Str::headline($tenantStatus),
    };
    $requestedStatusLabel = in_array($tenant->requested_status, ['active', 'inactive'], true)
        ? ucfirst((string) $tenant->requested_status)
        : 'Not recorded';
    $domain = $tenant->domains->first()?->domain;
    $statusHeading = match ($tenantStatus) {
        'active' => 'Workspace is active',
        'inactive' => 'Workspace access is inactive',
        'pending' => 'Provisioning is queued',
        'provisioning' => 'Provisioning is in progress',
        'failed' => 'Provisioning needs attention',
        default => 'Workspace status is unavailable',
    };
    $statusSummary = match ($tenantStatus) {
        'active' => 'Provisioning is verified and workspace access is available.',
        'inactive' => 'The tenant database is retained, but tenant users cannot access this workspace.',
        'pending' => 'Workspace access remains unavailable until a worker begins provisioning.',
        'provisioning' => 'Workspace access remains unavailable until verification completes.',
        'failed' => 'Workspace access remains unavailable until provisioning is repaired.',
        default => 'MAGJP could not find a current status for this tenant.',
    };
    $initialStageText = $tenantStatus === 'pending'
        ? 'Current stage: Waiting for a worker.'
        : null;
    $initialErrorText = $tenantStatus === 'failed'
        ? 'The latest provisioning attempt did not complete.'
        : null;
    $statusAlertClass = match ($tenantStatus) {
        'active' => 'alert-success',
        'pending', 'provisioning' => 'alert-info',
        'failed' => 'alert-danger',
        default => 'alert-warning',
    };
    $provisioningPolling = [
        'endpoint' => route('admin.tenants.provisioning-snapshot'),
        'initialUpdatedAt' => now()->toISOString(),
        'intervalMs' => 3000,
        'staleAfterMs' => 15000,
        'tenants' => [[
            'id' => $tenantPollingId,
            'name' => (string) $tenant->shop_name,
            'status' => $tenantStatus,
            'requested_status' => $tenant->requested_status === null
                ? null
                : (string) $tenant->requested_status,
            'attempt_state' => $tenantStatus === 'pending' ? 'pending' : null,
            'current_stage' => $tenantStatus === 'pending' ? 'pending' : null,
            'error' => $tenantStatus === 'failed'
                ? ['message' => 'The latest provisioning attempt did not complete.']
                : null,
            'terminal' => in_array($tenantStatus, ['active', 'inactive', 'failed'], true),
        ]],
    ];
@endphp

<x-layouts.super-admin :title="$tenant->shop_name">
    <div
        class="page-shell min-w-0"
        x-data='provisioningPoller(@js($provisioningPolling))'
    >
        <header class="border-b border-divider pb-5">
            <a href="{{ route('admin.tenants.index') }}" class="btn-ghost -ml-3">
                <x-lucide name="arrow-right" class="h-5 w-5 rotate-180" />
                Back to tenants
            </a>

            <div class="mt-3 flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-3">
                        <h1 class="page-heading break-words">{{ $tenant->shop_name }}</h1>
                        <x-badge
                            :status="$tenant->status"
                            x-bind:class='statusClassMap(tenant(@js($tenantPollingId)).status)'
                            x-text='statusLabel(tenant(@js($tenantPollingId)).status)'
                        >
                            {{ $statusLabel }}
                        </x-badge>
                    </div>
                    <p class="page-subheading break-all">Tenant ID: {{ $tenant->id }}</p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <x-button href="{{ route('admin.tenants.edit', $tenant) }}" variant="secondary">Edit tenant</x-button>
                    @if ($tenant->status === 'failed')
                        <button
                            type="button"
                            class="btn-secondary border-warning/60 text-warning hover:bg-warning-soft"
                            x-data
                            x-on:click="$dispatch('open-modal', 'repair-tenant')"
                        >
                            Repair provisioning
                        </button>
                    @endif
                    @if ($tenant->status !== 'inactive')
                        <button
                            type="button"
                            class="action-link-danger"
                            x-data
                            x-on:click="$dispatch('open-modal', 'deactivate-tenant')"
                        >
                            Deactivate
                        </button>
                    @endif
                </div>
            </div>
        </header>

        <section
            class="alert {{ $statusAlertClass }}"
            aria-label="Current workspace status"
            x-bind:class='alertClassMap(tenant(@js($tenantPollingId)).status)'
        >
            <p
                class="font-semibold"
                x-text='statusHeading(tenant(@js($tenantPollingId)))'
            >
                {{ $statusHeading }}
            </p>
            <p
                class="mt-1"
                x-text='statusSummary(tenant(@js($tenantPollingId)))'
            >
                {{ $statusSummary }}
            </p>
            <p
                class="mt-1 font-medium text-info"
                @if ($initialStageText === null) hidden @endif
                x-bind:hidden='!stageText(tenant(@js($tenantPollingId)))'
                x-text='stageText(tenant(@js($tenantPollingId)))'
            >
                {{ $initialStageText }}
            </p>
            <p
                class="mt-1 font-medium text-danger"
                @if ($initialErrorText === null) hidden @endif
                x-bind:hidden='!errorText(tenant(@js($tenantPollingId)))'
                x-text='errorText(tenant(@js($tenantPollingId)))'
            >
                {{ $initialErrorText }}
            </p>
        </section>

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

        <div class="grid gap-5 lg:grid-cols-2">
            <section class="surface-panel overflow-hidden" aria-labelledby="business-information-heading">
                <div class="border-b border-divider px-4 py-4 sm:px-5">
                    <h2 id="business-information-heading" class="section-heading">Business information</h2>
                    <p class="section-description">Shop identity and primary owner contact.</p>
                </div>
                <dl class="divide-y divide-divider px-4 sm:px-5">
                    <div class="grid gap-1 py-3 sm:grid-cols-[9rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Business name</dt>
                        <dd class="break-words text-app-body-sm font-medium text-ink">{{ $tenant->shop_name }}</dd>
                    </div>
                    <div class="grid gap-1 py-3 sm:grid-cols-[9rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Business address</dt>
                        <dd class="break-words text-app-body-sm text-ink">{{ $tenant->business_address ?: 'Not provided' }}</dd>
                    </div>
                    <div class="grid gap-1 py-3 sm:grid-cols-[9rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Owner name</dt>
                        <dd class="break-words text-app-body-sm text-ink">{{ $tenant->owner_name }}</dd>
                    </div>
                    <div class="grid gap-1 py-3 sm:grid-cols-[9rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Email address</dt>
                        <dd class="break-all text-app-body-sm text-ink">{{ $tenant->email }}</dd>
                    </div>
                    <div class="grid gap-1 py-3 sm:grid-cols-[9rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Contact number</dt>
                        <dd class="text-app-body-sm text-ink">{{ $tenant->phone_number ?: 'Not provided' }}</dd>
                    </div>
                </dl>
            </section>

            <section class="surface-panel overflow-hidden" aria-labelledby="workspace-information-heading">
                <div class="border-b border-divider px-4 py-4 sm:px-5">
                    <h2 id="workspace-information-heading" class="section-heading">Workspace information</h2>
                    <p class="section-description">Availability, domain, and account reference.</p>
                </div>
                <dl class="divide-y divide-divider px-4 sm:px-5">
                    <div class="grid gap-1 py-3 sm:grid-cols-[10rem_minmax(0,1fr)] sm:items-center sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Current status</dt>
                        <dd>
                            <x-badge
                                :status="$tenant->status"
                                x-bind:class='statusClassMap(tenant(@js($tenantPollingId)).status)'
                                x-text='statusLabel(tenant(@js($tenantPollingId)).status)'
                            >
                                {{ $statusLabel }}
                            </x-badge>
                        </dd>
                    </div>
                    <div class="grid gap-1 py-3 sm:grid-cols-[10rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Requested status</dt>
                        <dd
                            class="text-app-body-sm text-ink"
                            x-text='requestedStatusLabel(tenant(@js($tenantPollingId)).requested_status)'
                        >
                            {{ $requestedStatusLabel }}
                        </dd>
                    </div>
                    <div class="grid gap-1 py-3 sm:grid-cols-[10rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Username</dt>
                        <dd class="break-words text-app-body-sm text-ink">{{ $tenant->username ?: 'Not assigned' }}</dd>
                    </div>
                    <div class="grid gap-1 py-3 sm:grid-cols-[10rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Tenant domain</dt>
                        <dd class="break-all text-app-body-sm text-ink">{{ $domain ?: 'Not assigned' }}</dd>
                    </div>
                    <div class="grid gap-1 py-3 sm:grid-cols-[10rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Date created</dt>
                        <dd class="tabular-data text-app-body-sm text-ink">{{ $tenant->created_at->format('M j, Y, g:i A') }}</dd>
                    </div>
                    <div class="grid gap-1 py-3 sm:grid-cols-[10rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-app-label text-ink-muted">Provisioned</dt>
                        <dd class="tabular-data text-app-body-sm text-ink">
                            {{ $tenant->provisioned_at?->format('M j, Y, g:i A') ?: 'Not yet verified' }}
                        </dd>
                    </div>
                </dl>
            </section>
        </div>

        <section class="surface-panel overflow-hidden" aria-labelledby="tenant-staff-heading">
            <div class="flex flex-col gap-2 border-b border-divider px-4 py-4 sm:flex-row sm:items-start sm:justify-between sm:px-5">
                <div>
                    <h2 id="tenant-staff-heading" class="section-heading">Tenant staff</h2>
                    @if ($tenantDatabaseAvailable)
                        <p class="section-description">
                            {{ $staff->count() }} account{{ $staff->count() === 1 ? '' : 's' }} loaded from this tenant workspace.
                        </p>
                    @else
                        <p class="section-description">Staff is read only when the tenant runtime is verified and safely available.</p>
                    @endif
                </div>
                @if ($tenantDatabaseAvailable)
                    <span class="status-badge status-success">Available</span>
                @else
                    <span class="status-badge status-neutral">Not queried</span>
                @endif
            </div>

            @if (! $tenantDatabaseAvailable)
                <div class="p-4 sm:p-5">
                    @if (in_array($tenant->status, ['pending', 'provisioning'], true))
                        <div class="alert alert-info">
                            <p class="font-semibold">Staff is not available during provisioning</p>
                            <p class="mt-1">MAGJP did not open the tenant runtime connection. Staff becomes available after verified provisioning.</p>
                        </div>
                    @elseif ($tenant->status === 'failed')
                        <div class="alert alert-danger">
                            <p class="font-semibold">Staff is unavailable while provisioning needs repair</p>
                            <p class="mt-1">MAGJP did not query an unverified tenant runtime. Repair and verification must succeed first.</p>
                        </div>
                    @elseif ($tenant->status === 'inactive')
                        <div class="alert alert-warning">
                            <p class="font-semibold">Staff is hidden while the workspace is inactive</p>
                            <p class="mt-1">MAGJP did not query the tenant runtime because tenant access is currently revoked.</p>
                        </div>
                    @else
                        <div class="alert alert-warning">
                            <p class="font-semibold">Staff could not be loaded safely</p>
                            <p class="mt-1">Tenant details remain available, but the runtime readiness check or staff query did not complete. Try again later.</p>
                        </div>
                    @endif
                </div>
            @elseif ($staff->isEmpty())
                <div class="p-4 sm:p-5">
                    <div class="empty-state">
                        <h3 class="empty-state-title">No staff accounts found</h3>
                        <p class="empty-state-copy">This verified tenant workspace currently has no staff records to display.</p>
                    </div>
                </div>
            @else
                <div class="divide-y divide-divider md:hidden">
                    @foreach ($staff as $member)
                        <article class="p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <h3 class="text-app-label break-words text-ink">{{ $member->name }}</h3>
                                    <p class="mt-1 break-all text-app-body-sm text-ink-muted">{{ $member->email }}</p>
                                </div>
                                <x-badge :status="$member->is_active ? 'active' : 'inactive'">
                                    {{ $member->is_active ? 'Active' : 'Inactive' }}
                                </x-badge>
                            </div>
                            <p class="mt-3 text-app-body-sm text-ink-muted">
                                Role: <span class="font-medium text-ink">{{ \Illuminate\Support\Str::headline((string) $member->role) }}</span>
                            </p>
                        </article>
                    @endforeach
                </div>

                <div class="table-region hidden rounded-none border-0 md:block">
                    <table class="table-soft">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col">Email</th>
                                <th scope="col">Role</th>
                                <th scope="col">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($staff as $member)
                                <tr>
                                    <td class="font-semibold">{{ $member->name }}</td>
                                    <td class="break-all">{{ $member->email }}</td>
                                    <td>
                                        <x-badge :status="$member->role">
                                            {{ \Illuminate\Support\Str::headline((string) $member->role) }}
                                        </x-badge>
                                    </td>
                                    <td>
                                        <x-badge :status="$member->is_active ? 'active' : 'inactive'">
                                            {{ $member->is_active ? 'Active' : 'Inactive' }}
                                        </x-badge>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>

    @if ($tenant->status === 'failed')
        <x-modal
            name="repair-tenant"
            maxWidth="md"
            labelledby="repair-tenant-title"
            :show="$errors->has('admin_password')"
            focusable
        >
            <form method="POST" action="{{ route('admin.tenants.repair', $tenant) }}" class="p-5 sm:p-6">
                @csrf

                <div class="pr-10">
                    <h2 id="repair-tenant-title" class="section-heading">Repair {{ $tenant->shop_name }}</h2>
                    <p class="section-description">Retry this failed provisioning attempt from its safe checkpoint.</p>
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
                        id="admin-password"
                        type="password"
                        autocomplete="new-password"
                        minlength="8"
                        maxlength="255"
                        helper="Use at least 8 characters. Share it with the shop administrator through a secure channel."
                        required
                    />
                </div>

                <div class="mt-6 flex flex-col-reverse gap-2 border-t border-divider pt-4 sm:flex-row sm:justify-end">
                    <button type="button" class="btn-secondary" x-on:click="$dispatch('close-modal', 'repair-tenant')">Cancel</button>
                    <button type="submit" class="btn-primary">Queue repair</button>
                </div>
            </form>
        </x-modal>
    @endif

    @if ($tenant->status !== 'inactive')
        <x-modal
            name="deactivate-tenant"
            maxWidth="md"
            labelledby="deactivate-tenant-title"
            :close-on-backdrop="false"
        >
            <div class="p-5 sm:p-6">
                <div class="pr-10">
                    <h2 id="deactivate-tenant-title" class="section-heading">Deactivate {{ $tenant->shop_name }}?</h2>
                    <p class="section-description">Confirm the access change before continuing.</p>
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
                    <button type="button" class="btn-secondary" x-on:click="$dispatch('close-modal', 'deactivate-tenant')">Cancel</button>
                    <form action="{{ route('admin.tenants.destroy', $tenant) }}" method="POST">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn-danger w-full sm:w-auto">Deactivate tenant</button>
                    </form>
                </div>
            </div>
        </x-modal>
    @endif
</x-layouts.super-admin>
