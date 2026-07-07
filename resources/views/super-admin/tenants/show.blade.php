<x-layouts.super-admin :fixed-viewport="true">
    <div class="mx-auto flex h-full min-h-0 max-w-7xl flex-col gap-4">
        <section class="shrink-0 overflow-hidden rounded-2xl bg-slate-950 px-5 py-5 text-white shadow-sm ring-1 ring-slate-900/10 sm:px-6">
            <div class="grid gap-5 lg:grid-cols-[1.25fr_auto] lg:items-center">
                <div>
                    <a href="{{ route('admin.tenants.index') }}" class="inline-flex items-center gap-2 text-sm font-semibold text-cyan-200 transition hover:text-white">
                        <i class="fas fa-arrow-left text-xs"></i>
                        Back to Tenants
                    </a>
                    <p class="mt-4 text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Tenant Profile</p>
                    <div class="mt-2 flex flex-wrap items-center gap-3">
                        <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">{{ $tenant->shop_name }}</h1>
                        <x-badge status="{{ $tenant->status }}">{{ ucfirst($tenant->status) }}</x-badge>
                    </div>
                    <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-300">Tenant ID: {{ $tenant->id }}</p>
                </div>

                <div class="grid gap-3 sm:grid-cols-[auto_auto] sm:items-center">
                    <div class="rounded-2xl bg-white/[0.06] px-5 py-4 shadow-sm ring-1 ring-white/10 backdrop-blur">
                        <p class="text-xs font-semibold uppercase tracking-[0.14em] text-cyan-300">Staff Members</p>
                        <p class="mt-2 text-3xl font-semibold">{{ $staff->count() }}</p>
                    </div>
                    <x-button href="{{ route('admin.tenants.edit', $tenant->id) }}" variant="secondary" class="border-white/10 bg-white/[0.06] text-white hover:bg-white/[0.1]">
                        <i class="fas fa-edit"></i>
                        Edit Tenant
                    </x-button>
                </div>
            </div>
        </section>

        <div class="grid shrink-0 grid-cols-1 gap-4 lg:grid-cols-2">
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="mb-4 flex items-center gap-3">
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-cyan-50 text-cyan-700 ring-1 ring-cyan-100"><i class="fas fa-building"></i></span>
                    <div>
                        <h2 class="text-base font-semibold text-slate-950">Business Information</h2>
                        <p class="text-sm text-slate-500">Shop and owner details.</p>
                    </div>
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Business Name</p>
                        <p class="mt-1 text-sm font-semibold text-slate-950">{{ $tenant->shop_name }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Owner</p>
                        <p class="mt-1 text-sm font-semibold text-slate-950">{{ $tenant->owner_name }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Contact</p>
                        <p class="mt-1 text-sm text-slate-900">{{ $tenant->phone_number ?? 'N/A' }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Email</p>
                        <p class="mt-1 truncate text-sm text-slate-900">{{ $tenant->email }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3 sm:col-span-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Business Address</p>
                        <p class="mt-1 text-sm text-slate-900">{{ $tenant->data['business_address'] ?? 'N/A' }}</p>
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="mb-4 flex items-center gap-3">
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100"><i class="fas fa-shield-alt"></i></span>
                    <div>
                        <h2 class="text-base font-semibold text-slate-950">Account Details</h2>
                        <p class="text-sm text-slate-500">Workspace access and domain.</p>
                    </div>
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Status</p>
                        <div class="mt-1"><x-badge status="{{ $tenant->status }}">{{ ucfirst($tenant->status) }}</x-badge></div>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Username</p>
                        <p class="mt-1 text-sm text-slate-900">{{ $tenant->data['username'] ?? 'N/A' }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3 sm:col-span-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Domain</p>
                        <p class="mt-1 break-all font-mono text-sm text-slate-900">{{ $tenant->domains->first()?->domain ?? 'N/A' }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3 sm:col-span-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Created</p>
                        <p class="mt-1 text-sm text-slate-900">{{ $tenant->created_at->format('M d, Y H:i') }}</p>
                    </div>
                </div>
            </section>
        </div>

        <section class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="shrink-0 border-b border-slate-100 px-5 py-4">
                <h2 class="text-base font-semibold text-slate-950">Tenant Staff</h2>
                <p class="mt-1 text-sm text-slate-500">{{ $staff->count() }} assigned account{{ $staff->count() === 1 ? '' : 's' }}.</p>
            </div>
            <div class="min-h-0 flex-1 overflow-auto">
                <table class="table-soft w-full min-w-[720px]">
                    <thead class="sticky top-0 z-10 border-b border-slate-200 bg-slate-50 text-slate-600">
                        <tr>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($staff as $member)
                            <tr>
                                <td class="font-medium text-slate-950">{{ $member->name }}</td>
                                <td class="text-slate-600">{{ $member->email }}</td>
                                <td><x-badge status="{{ $member->role }}">{{ ucfirst(str_replace('_', ' ', $member->role)) }}</x-badge></td>
                                <td><x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}">{{ $member->is_active ? 'Active' : 'Inactive' }}</x-badge></td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="py-8 text-center text-slate-500">No staff members assigned.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-layouts.super-admin>