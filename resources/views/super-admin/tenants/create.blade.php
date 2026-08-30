<x-layouts.super-admin title="Create tenant">
    <div class="page-shell">
        <header class="border-b border-divider pb-5">
            <a href="{{ route('admin.tenants.index') }}" class="btn-ghost -ml-3">
                <x-lucide name="arrow-right" class="h-5 w-5 rotate-180" />
                Back to tenants
            </a>
            <h1 class="page-heading mt-3">Create tenant</h1>
            <p class="page-subheading">
                Add a shop workspace to MAGJP and queue its isolated database provisioning.
            </p>
        </header>

        <div class="alert alert-info">
            <p class="font-semibold">Provisioning starts after submission</p>
            <p class="mt-1">
                MAGJP creates the tenant in a pending state. Its requested availability is applied only after database, access, and shop-admin verification succeed.
            </p>
        </div>

        <section class="surface-panel overflow-hidden" aria-labelledby="tenant-details-heading">
            <div class="border-b border-divider px-4 py-4 sm:px-6">
                <h2 id="tenant-details-heading" class="section-heading">Tenant and owner details</h2>
                <p class="section-description">Fields marked required must be completed before provisioning can be queued.</p>
            </div>

            <form action="{{ route('admin.tenants.store') }}" method="POST" class="p-4 sm:p-6">
                @csrf

                <x-form-errors />

                <div class="mt-5 grid gap-x-5 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <x-input
                            label="Business name"
                            name="shop_name"
                            placeholder="Example Repair Shop"
                            autocomplete="organization"
                            maxlength="100"
                            required
                        />
                    </div>

                    <div class="md:col-span-2">
                        <x-input
                            label="Business address"
                            name="business_address"
                            placeholder="Street, barangay, city, province"
                            autocomplete="street-address"
                            maxlength="255"
                            helper="Optional. Use the shop's operating address."
                        />
                    </div>

                    <x-input
                        label="Owner name"
                        name="owner_name"
                        placeholder="Full name"
                        autocomplete="name"
                        maxlength="100"
                        required
                    />

                    <x-input
                        label="Email address"
                        name="email"
                        type="email"
                        placeholder="owner@example.com"
                        autocomplete="email"
                        maxlength="255"
                        helper="This email becomes the default shop administrator login."
                        required
                    />

                    <x-input
                        label="Contact number"
                        name="phone_number"
                        type="tel"
                        inputmode="tel"
                        minlength="11"
                        maxlength="32"
                        pattern="[0-9+() -]+"
                        placeholder="0917 123 4567 or +63 917 123 4567"
                        autocomplete="tel"
                        helper="Optional. Use 09 or +63. Spaces, hyphens, and parentheses are accepted."
                    />

                    <x-input
                        label="Username"
                        name="username"
                        placeholder="Optional account reference"
                        autocomplete="off"
                        maxlength="50"
                        helper="Optional. Tenant authentication currently uses the email address."
                    />

                    <x-input
                        label="Temporary password"
                        name="password"
                        type="password"
                        autocomplete="new-password"
                        minlength="8"
                        maxlength="255"
                        helper="Use at least 8 characters. MAGJP hashes it before the provisioning job is queued."
                        required
                    />

                    <x-select
                        label="Requested status"
                        name="status"
                        :options="['active' => 'Active after verification', 'inactive' => 'Keep inactive after verification']"
                        value="active"
                        helper="This is the desired workspace availability after provisioning succeeds."
                        required
                    />
                </div>

                <div class="mt-2 flex flex-col-reverse gap-2 border-t border-divider pt-5 sm:flex-row sm:justify-end">
                    <x-button href="{{ route('admin.tenants.index') }}" variant="secondary">Cancel</x-button>
                    <x-button type="submit">Queue tenant provisioning</x-button>
                </div>
            </form>
        </section>
    </div>
</x-layouts.super-admin>
