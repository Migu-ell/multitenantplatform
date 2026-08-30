<x-layouts.app title="Add staff member">
    <div class="page-shell max-w-3xl">
        <header>
            <a href="{{ route('app.staff.index') }}" class="action-link -ml-3 mb-3">
                Back to staff
            </a>
            <h1 class="page-heading">Add staff member</h1>
            <p class="page-subheading">Create an active account for a cashier or technician.</p>
        </header>

        <section class="surface-panel" aria-labelledby="staff-account-details">
            <div class="border-b border-divider px-4 py-4 sm:px-6">
                <h2 id="staff-account-details" class="section-heading">Account details</h2>
                <p class="section-description">Choose the role that matches the work this person will perform.</p>
            </div>

            <form action="{{ route('app.staff.store') }}" method="POST" class="p-4 sm:p-6">
                @csrf

                <x-form-errors />

                <x-input
                    label="Full name"
                    name="name"
                    placeholder="Enter the staff member's name"
                    autocomplete="name"
                    maxlength="150"
                    required
                />

                <x-input
                    label="Email address"
                    name="email"
                    type="email"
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
                    placeholder="Select a staff role"
                    helper="Cashiers use the point of sale. Technicians work with assigned repair jobs."
                    required
                />

                <x-input
                    label="Password"
                    name="password"
                    type="password"
                    placeholder="Enter a secure password"
                    autocomplete="new-password"
                    minlength="12"
                    maxlength="255"
                    helper="Use 12 to 255 characters. Share this password securely with the staff member."
                    required
                />

                <p class="alert alert-info mt-2">
                    This account becomes active immediately after it is created.
                </p>

                <div class="mt-6 flex flex-col-reverse gap-3 border-t border-divider pt-5 sm:flex-row sm:justify-end">
                    <x-button href="{{ route('app.staff.index') }}" variant="secondary" class="w-full sm:w-auto">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary" class="w-full sm:w-auto">
                        Create staff member
                    </x-button>
                </div>
            </form>
        </section>
    </div>
</x-layouts.app>
