<x-layouts.super-admin>
    <div class="max-w-4xl mx-auto">
        <section class="workspace-hero mb-8 overflow-hidden rounded-2xl bg-slate-950 px-6 py-8 text-white shadow-sm ring-1 ring-slate-900/10">
            <div class="workspace-hero-copy space-y-4">
                <a href="{{ route('admin.tenants.index') }}" class="inline-flex items-center gap-2 text-sm font-semibold text-cyan-200 transition hover:text-white">
                    <i class="fas fa-arrow-left text-xs"></i>
                    Back to Tenants
                </a>
                <p class="workspace-mobile-redundant text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Tenant Onboarding</p>
                <h1 class="text-3xl font-semibold tracking-tight sm:text-4xl">Create New Tenant</h1>
                <p class="workspace-mobile-redundant max-w-2xl text-sm leading-6 text-slate-300 sm:text-base">Add a shop and its owner account.</p>
            </div>
        </section>
        <x-card>
            <x-form-errors />

            <form action="{{ route('admin.tenants.store') }}" method="POST" class="space-y-6">
                @csrf

                <div class="grid grid-cols-1 gap-6">
                    <x-input label="Business Name" name="shop_name" placeholder="e.g., TechRepair Shop" required />
                    <x-input label="Business Address" name="business_address" placeholder="123 Main St, Makati City" />
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input label="Owner Name" name="owner_name" placeholder="Full name of shop owner" required />
                    <x-input label="Email Address" name="email" type="email" placeholder="owner@example.com" required />
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input label="Contact Number" name="phone_number" type="tel" inputmode="numeric" maxlength="11" pattern="09[0-9]{9}" data-mobile-number placeholder="09171234567" required />
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <x-input label="Password" name="password" type="password" placeholder="Enter password" required />
                    <x-select label="Status" name="status" :options="['active' => 'Active', 'inactive' => 'Inactive']" value="active" required />
                </div>

                <x-tenant-tier-select value="starter" />

                <div class="pt-4 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button href="{{ route('admin.tenants.index') }}" variant="secondary">Cancel</x-button>
                    <x-button type="submit" variant="primary"><i class="fas fa-save"></i> Save Tenant</x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.super-admin>
