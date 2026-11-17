<x-layouts.super-admin :fixed-viewport="true">
    <div class="mx-auto flex h-full min-h-0 max-w-5xl flex-col gap-4">
        <section class="workspace-hero shrink-0 overflow-hidden rounded-2xl bg-slate-950 px-5 py-5 text-white shadow-sm ring-1 ring-slate-900/10 sm:px-6">
            <div class="workspace-hero-grid grid gap-5 lg:grid-cols-[1fr_auto] lg:items-center">
                <div class="workspace-hero-copy">
                    <a href="{{ route('admin.tenants.show', $tenant->id) }}" class="inline-flex items-center gap-2 text-sm font-semibold text-cyan-200 transition hover:text-white">
                        <i class="fas fa-arrow-left text-xs"></i>
                        Back to Tenant Profile
                    </a>
                    <p class="workspace-mobile-redundant mt-4 text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Tenant Account</p>
                    <h1 class="mt-2 text-2xl font-semibold tracking-tight sm:text-3xl">Edit {{ $tenant->shop_name }}</h1>
                    <p class="workspace-mobile-redundant mt-2 max-w-2xl text-sm leading-6 text-slate-300">Update shop, owner, and account details.</p>
                </div>
                <div class="workspace-hero-stat rounded-2xl bg-white/[0.06] px-5 py-4 shadow-sm ring-1 ring-white/10 backdrop-blur">
                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-cyan-300">Current Status</p>
                    <div class="mt-3"><x-badge status="{{ $tenant->status }}">{{ ucfirst($tenant->status) }}</x-badge></div>
                </div>
            </div>
        </section>

        <section class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="shrink-0 border-b border-slate-100 px-5 py-4">
                <h2 class="text-base font-semibold text-slate-950">Tenant Information</h2>
                <p class="mt-1 text-sm text-slate-500">Shop, owner, and sign-in details.</p>
            </div>

            <div class="min-h-0 flex-1 overflow-y-auto p-5">
                <x-form-errors />

                <form action="{{ route('admin.tenants.update', $tenant->id) }}" method="POST" class="space-y-5">
                    @csrf
                    @method('PUT')

                    <div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-4">
                        <div class="mb-4 flex items-center gap-3">
                            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-cyan-50 text-cyan-700 ring-1 ring-cyan-100"><i class="fas fa-building"></i></span>
                            <div>
                                <h3 class="text-sm font-semibold text-slate-950">Business Details</h3>
                                <p class="text-sm text-slate-500">Shop name and location.</p>
                            </div>
                        </div>
                        <div class="grid gap-4">
                            <div>
                                <x-input-label for="shop_name" value="Business name" />
                                <x-text-input id="shop_name" name="shop_name" value="{{ old('shop_name', $tenant->shop_name) }}" class="mt-2 block w-full" required />
                                <x-input-error :messages="$errors->get('shop_name')" class="mt-2" />
                            </div>
                            <div>
                                <x-input-label for="business_address" value="Business address" />
                                <x-text-input id="business_address" name="business_address" value="{{ old('business_address', $tenant->business_address ?? '') }}" class="mt-2 block w-full" />
                                <x-input-error :messages="$errors->get('business_address')" class="mt-2" />
                            </div>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-4">
                        <div class="mb-4 flex items-center gap-3">
                            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100"><i class="fas fa-user-tie"></i></span>
                            <div>
                                <h3 class="text-sm font-semibold text-slate-950">Owner Details</h3>
                                <p class="text-sm text-slate-500">The shop's primary contact.</p>
                            </div>
                        </div>
                        <div class="grid gap-4 md:grid-cols-2">
                            <div>
                                <x-input-label for="owner_name" value="Owner name" />
                                <x-text-input id="owner_name" name="owner_name" value="{{ old('owner_name', $tenant->owner_name) }}" class="mt-2 block w-full" required />
                                <x-input-error :messages="$errors->get('owner_name')" class="mt-2" />
                            </div>
                            <div>
                                <x-input-label for="phone_number" value="Contact number" />
                                <x-text-input id="phone_number" name="phone_number" type="tel" inputmode="numeric" maxlength="11" pattern="09[0-9]{9}" data-mobile-number value="{{ old('phone_number', $tenant->phone_number) }}" class="mt-2 block w-full" required />
                                <x-input-error :messages="$errors->get('phone_number')" class="mt-2" />
                            </div>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-4">
                        <div class="mb-4 flex items-center gap-3">
                            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-50 text-amber-700 ring-1 ring-amber-100"><i class="fas fa-shield-alt"></i></span>
                            <div>
                                <h3 class="text-sm font-semibold text-slate-950">Account Access</h3>
                                <p class="text-sm text-slate-500">Control whether this tenant can access the platform.</p>
                            </div>
                        </div>
                        <div>
                            <x-input-label for="status" value="Status" />
                            <select id="status" name="status" required class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm font-medium text-slate-950 shadow-sm transition focus:border-emerald-500 focus:outline-none focus:ring-4 focus:ring-emerald-500/10">
                                <option value="active" {{ old('status', $tenant->status) === 'active' ? 'selected' : '' }}>Active</option>
                                <option value="inactive" {{ old('status', $tenant->status) === 'inactive' ? 'selected' : '' }}>Inactive</option>
                            </select>
                            <x-input-error :messages="$errors->get('status')" class="mt-2" />
                        </div>
                    </div>

                    <x-tenant-tier-select :value="$tenant->effectiveSubscriptionTier()->value" />

                    <div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-4">
                        <h3 class="text-sm font-semibold text-slate-950">Shop administrator email</h3>
                        <p class="mt-1 text-sm text-slate-600">Manage the existing shop administrator's sign-in and recovery email on the tenant profile.</p>
                        <a href="{{ route('admin.tenants.show', $tenant->id) }}#administrator-email" class="mt-3 inline-flex min-h-11 items-center text-sm font-semibold text-teal-700 underline underline-offset-4 hover:text-teal-900">Change shop admin email</a>
                    </div>

                    <div class="sticky bottom-0 -mx-5 flex flex-col gap-3 border-t border-slate-100 bg-white/95 px-5 py-4 backdrop-blur sm:flex-row sm:justify-end">
                        <x-button href="{{ route('admin.tenants.show', $tenant->id) }}" variant="secondary">Cancel</x-button>
                        <x-button type="submit" variant="primary"><i class="fas fa-save"></i> Save Changes</x-button>
                    </div>
                </form>
            </div>
        </section>
    </div>
</x-layouts.super-admin>
