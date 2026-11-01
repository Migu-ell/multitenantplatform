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

            <form action="{{ route('app.staff.store') }}" method="POST" class="space-y-6">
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

                <x-input label="Temporary password" name="password" type="password" placeholder="At least 12 characters" required />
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
        </x-card>
    </div>
</x-layouts.app>
