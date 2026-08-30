<x-layouts.app title="Edit staff account">
    <div class="page-shell max-w-3xl">
        <header>
            <a href="{{ route('app.staff.index') }}" class="action-link -ml-3 mb-3">
                Back to staff
            </a>

            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <h1 class="page-heading">Edit staff account</h1>
                    <p class="page-subheading break-words">{{ $member->name }} · {{ $member->email }}</p>
                </div>
                <x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}" class="w-fit shrink-0">
                    {{ $member->is_active ? 'Active' : 'Inactive' }}
                </x-badge>
            </div>
        </header>

        @unless ($member->is_active)
            <div class="alert alert-warning" role="status">
                This account is inactive. Updating its details will not restore sign-in access.
            </div>
        @endunless

        <section class="surface-panel" aria-labelledby="staff-account-details">
            <div class="border-b border-divider px-4 py-4 sm:px-6">
                <h2 id="staff-account-details" class="section-heading">Account details</h2>
                <p class="section-description">Update the person's identity, role, or password.</p>
            </div>

            <form action="{{ route('app.staff.update', $member->id) }}" method="POST" class="p-4 sm:p-6">
                @csrf
                @method('PUT')

                <x-form-errors />

                <x-input
                    label="Full name"
                    name="name"
                    value="{{ $member->name }}"
                    placeholder="Enter the staff member's name"
                    autocomplete="name"
                    maxlength="150"
                    required
                />

                <x-input
                    label="Email address"
                    name="email"
                    type="email"
                    value="{{ $member->email }}"
                    placeholder="staff@example.com"
                    autocomplete="email"
                    autocapitalize="none"
                    spellcheck="false"
                    maxlength="150"
                    required
                />

                <x-select
                    label="Role"
                    name="role"
                    :options="['cashier' => 'Cashier', 'technician' => 'Technician']"
                    value="{{ $member->role }}"
                    placeholder="Select a staff role"
                    helper="Cashiers use the point of sale. Technicians work with assigned repair jobs."
                    required
                />

                <x-input
                    label="New password"
                    name="password"
                    type="password"
                    placeholder="Leave blank to keep the current password"
                    autocomplete="new-password"
                    minlength="12"
                    maxlength="255"
                    helper="Optional. A replacement password must contain 12 to 255 characters."
                />

                <div class="mt-6 flex flex-col-reverse gap-3 border-t border-divider pt-5 sm:flex-row sm:justify-end">
                    <x-button href="{{ route('app.staff.index') }}" variant="secondary" class="w-full sm:w-auto">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary" class="w-full sm:w-auto">
                        Save changes
                    </x-button>
                </div>
            </form>
        </section>
    </div>
</x-layouts.app>
