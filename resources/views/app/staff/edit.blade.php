<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.staff.index') }}" class="inline-flex min-h-11 items-center text-teal-700 hover:text-teal-900 text-sm font-medium mb-4">
                <i class="fas fa-arrow-left"></i> Back to Staff
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Edit {{ $member->name }}</h1>
            <p class="text-gray-600 mt-2">Update this staff account.</p>
        </div>

        <!-- Edit Form -->
        <x-card>
            <x-form-errors />

            <form action="{{ route('app.staff.update', $member->id) }}" method="POST" class="space-y-6">
                @csrf
                @method('PUT')

                <x-input
                    label="Full Name"
                    name="name"
                    value="{{ $member->name }}"
                    placeholder="Staff member's name"
                    required
                />

                <x-input
                    label="Username"
                    name="username"
                    value="{{ $member->username }}"
                    placeholder="e.g., ana.reyes"
                    required
                />
                <p class="-mt-3 text-xs text-slate-600">Setting a username changes this staff member’s sign-in from email to username.</p>

                <x-input
                    label="Email (optional)"
                    name="email"
                    type="email"
                    value="{{ $member->email }}"
                    placeholder="staff@example.com"
                />

                <x-select
                    label="Role"
                    name="role"
                    :options="['cashier' => 'Cashier', 'technician' => 'Technician']"
                    value="{{ $member->role }}"
                    placeholder="Select staff role"
                    required
                />

                <div class="pt-4 flex justify-end gap-3">
                    <x-button href="{{ route('app.staff.index') }}" variant="secondary">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary">
                        <i class="fas fa-save"></i> Update Staff
                    </x-button>
                </div>
            </form>
        </x-card>

        <div class="mt-6 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-lg font-semibold text-slate-950">Staff password</h2>
            <p class="mt-2 text-sm leading-6 text-slate-600">Reset this staff member's password with a six-digit code sent only to your shop administrator email.</p>
            <a href="{{ route('app.staff.password.edit', $member->id) }}" class="mt-4 inline-flex items-center gap-2 text-sm font-semibold text-emerald-700 underline-offset-4 hover:text-emerald-800 hover:underline focus-visible:rounded focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600">Reset staff password <span aria-hidden="true">&rarr;</span></a>
        </div>
    </div>
</x-layouts.app>
