<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.staff.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Staff
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Edit Staff Member: {{ $member->name }}</h1>
            <p class="text-gray-600 mt-2">Update staff account details</p>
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
                    label="Email" 
                    name="email" 
                    type="email"
                    value="{{ $member->email }}"
                    placeholder="staff@example.com" 
                    required
                />

                <x-select 
                    label="Role" 
                    name="role" 
                    :options="['cashier' => 'Cashier', 'technician' => 'Technician']" 
                    value="{{ $member->role }}"
                    placeholder="Select staff role"
                    required
                />

                <x-input 
                    label="New Password (optional)" 
                    name="password" 
                    type="password"
                    placeholder="Leave blank to keep current password" 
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
    </div>
</x-layouts.app>
