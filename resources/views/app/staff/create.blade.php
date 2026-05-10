<x-layouts.app>
    <div class="max-w-4xl mx-auto">
        <!-- Page Header -->
        <div class="mb-8">
            <a href="{{ route('app.staff.index') }}" class="text-green-600 hover:text-green-900 text-sm font-medium mb-4 inline-block">
                <i class="fas fa-arrow-left"></i> Back to Staff
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Add New Staff Member</h1>
            <p class="text-gray-600 mt-2">Create account for cashier or technician</p>
        </div>
        
        <!-- Create Form -->
        <x-card x-data="{ 
            showPassword: false, 
            generatedPassword: '',
            generatePassword() {
                const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
                this.generatedPassword = '';
                for (let i = 0; i < 12; i++) {
                    this.generatedPassword += chars.charAt(Math.floor(Math.random() * chars.length));
                }
                document.getElementById('password').value = this.generatedPassword;
            },
            copyPassword() {
                navigator.clipboard.writeText(this.generatedPassword);
                alert('Password copied to clipboard!');
            }
        }">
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
                    label="Email" 
                    name="email" 
                    type="email"
                    placeholder="staff@example.com" 
                    required
                />
                
                <x-select 
                    label="Role" 
                    name="role" 
                    :options="['cashier' => 'Cashier', 'technician' => 'Technician']" 
                    placeholder="Select staff role"
                    required
                />
                
                <!-- Password Generation -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Password</label>
                    <div class="flex gap-2">
                        <input type="text" id="password" name="password" 
                               class="flex-1 px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-green-500"
                               placeholder="Generated password" readonly>
                        <button type="button" @click="generatePassword()" class="px-4 py-2 bg-gray-200 text-gray-900 rounded-lg hover:bg-gray-300 font-medium text-sm">
                            Generate
                        </button>
                        <button type="button" @click="copyPassword()" x-show="generatedPassword" 
                                class="px-4 py-2 bg-blue-200 text-blue-900 rounded-lg hover:bg-blue-300 font-medium text-sm">
                            Copy
                        </button>
                    </div>
                    <p class="text-xs text-gray-600 mt-1">Password will be auto-generated. Staff can change it on first login.</p>
                </div>
                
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
