@php
    $requestedStatus = in_array($tenant->requested_status, ['active', 'inactive'], true)
        ? $tenant->requested_status
        : (in_array($tenant->status, ['active', 'inactive'], true) ? $tenant->status : 'inactive');
    $statusLabel = \Illuminate\Support\Str::headline((string) $tenant->status);
@endphp

<x-layouts.super-admin :title="'Edit '.$tenant->shop_name">
    <div class="page-shell">
        <header class="border-b border-divider pb-5">
            <a href="{{ route('admin.tenants.show', $tenant) }}" class="btn-ghost -ml-3">
                <x-lucide name="arrow-right" class="h-5 w-5 rotate-180" />
                Back to tenant
            </a>

            <div class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <h1 class="page-heading break-words">Edit {{ $tenant->shop_name }}</h1>
                    <p class="page-subheading">Update supported tenant details and requested workspace availability.</p>
                </div>
                <x-badge :status="$tenant->status">{{ $statusLabel }}</x-badge>
            </div>
        </header>

        <div class="alert alert-info">
            <p class="font-semibold">Login email is not changed here</p>
            <p class="mt-1 break-words">
                The shop administrator email remains <strong>{{ $tenant->email }}</strong>. This form does not reset credentials.
            </p>
        </div>

        <section class="surface-panel overflow-hidden" aria-labelledby="edit-tenant-details-heading">
            <div class="border-b border-divider px-4 py-4 sm:px-6">
                <h2 id="edit-tenant-details-heading" class="section-heading">Tenant details</h2>
                <p class="section-description">Changes are validated before MAGJP updates the central tenant record.</p>
            </div>

            <form action="{{ route('admin.tenants.update', $tenant) }}" method="POST" class="p-4 sm:p-6">
                @csrf
                @method('PUT')

                <x-form-errors />

                <div class="mt-5 grid gap-x-5 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <x-input
                            label="Business name"
                            name="shop_name"
                            :value="$tenant->shop_name"
                            autocomplete="organization"
                            maxlength="100"
                            required
                        />
                    </div>

                    <div class="md:col-span-2">
                        <x-input
                            label="Business address"
                            name="business_address"
                            :value="$tenant->business_address"
                            autocomplete="street-address"
                            maxlength="255"
                            helper="Optional. Use the shop's operating address."
                        />
                    </div>

                    <x-input
                        label="Owner name"
                        name="owner_name"
                        :value="$tenant->owner_name"
                        autocomplete="name"
                        maxlength="100"
                        required
                    />

                    <x-input
                        label="Contact number"
                        name="phone_number"
                        type="tel"
                        :value="$tenant->phone_number"
                        autocomplete="tel"
                        inputmode="tel"
                        minlength="11"
                        maxlength="32"
                        pattern="[0-9+() -]+"
                        placeholder="0917 123 4567 or +63 917 123 4567"
                        helper="Optional. Use 09 or +63. Spaces, hyphens, and parentheses are accepted."
                    />

                    <x-input
                        label="Username"
                        name="username"
                        :value="$tenant->username"
                        autocomplete="off"
                        maxlength="50"
                        helper="Optional account reference. Tenant authentication currently uses the email address."
                    />

                    <x-select
                        label="Requested status"
                        name="status"
                        :options="['active' => 'Active', 'inactive' => 'Inactive']"
                        :value="$requestedStatus"
                        helper="Active is accepted only after provisioning or a verified legacy copy is ready."
                        required
                    />
                </div>

                <div class="mt-2 flex flex-col-reverse gap-2 border-t border-divider pt-5 sm:flex-row sm:justify-end">
                    <x-button href="{{ route('admin.tenants.show', $tenant) }}" variant="secondary">Cancel</x-button>
                    <x-button type="submit">Save changes</x-button>
                </div>
            </form>
        </section>
    </div>
</x-layouts.super-admin>
