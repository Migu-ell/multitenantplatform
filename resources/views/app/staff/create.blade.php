<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.staff.index') }}" class="inline-flex min-h-11 items-center text-teal-700 hover:text-teal-900 text-sm font-medium mb-4">
                <i class="fas fa-arrow-left"></i> Back to Staff
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Add Staff Member</h1>
            <p class="text-gray-600 mt-2">Create a cashier or technician account.</p>
        </div>

        <!-- Create Form -->
        <x-card>
            <x-form-errors />

            <div data-password-recovery>
            <form action="{{ route('app.staff.store') }}" method="POST" class="space-y-6" data-password-recovery-reset>
                @csrf

                <x-input
                    label="Full Name"
                    name="name"
                    placeholder="Staff member's name"
                    required
                />

                <x-input
                    label="Username"
                    name="username"
                    placeholder="e.g., ana.reyes"
                    required
                />
                <p class="-mt-3 text-xs text-slate-600">Staff sign in with this username. Use 3–50 letters, numbers, dots, underscores or hyphens.</p>

                <x-input
                    label="Email (optional)"
                    name="email"
                    type="email"
                    placeholder="staff@example.com"
                />

                <x-select
                    label="Role"
                    name="role"
                    :options="['cashier' => 'Cashier', 'technician' => 'Technician']"
                    placeholder="Select staff role"
                    required
                />

                <div>
                    <x-input label="Temporary password" name="password" type="password" minlength="12" maxlength="255" autocomplete="new-password" aria-describedby="password-help" required />
                    <p id="password-help" data-password-length-status data-met="false" class="-mt-3 flex items-center gap-1.5 text-xs leading-5 text-slate-600">
                        <x-lucide name="x" class="h-4 w-4 shrink-0" data-password-length-cross />
                        <x-lucide name="check" class="h-4 w-4 shrink-0" data-password-length-check hidden />
                        <span>At least 12 characters</span>
                        <span class="sr-only" data-password-length-feedback aria-live="polite">Minimum length not met.</span>
                    </p>
                </div>

                <div>
                    <x-input label="Confirm temporary password" name="password_confirmation" type="password" minlength="12" maxlength="255" autocomplete="new-password" aria-describedby="password-confirmation-feedback" required />
                    <p id="password-confirmation-feedback" data-password-confirmation-error hidden aria-live="polite" class="-mt-3 text-sm text-red-700"></p>
                </div>
                <p class="-mt-3 text-xs text-slate-600">Give this password to the staff member securely. They must choose a personal password when they first sign in. Forgotten passwords are reset by the shop administrator.</p>

                <div class="pt-4 flex justify-end gap-3">
                    <x-button href="{{ route('app.staff.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary">
                        <i class="fas fa-save"></i> Create Staff
                    </x-button>
                </div>
            </form>
            </div>
        </x-card>
    </div>
</x-layouts.app>
