<x-layouts.app title="Settings - Multi Tenant Platform">
    <div class="mx-auto max-w-4xl space-y-6">
        <header>
            <h1 class="text-2xl font-semibold text-slate-950">Settings</h1>
            <p class="mt-2 text-sm text-slate-600">{{ $role === 'shop_admin' ? 'Your account, password, and shop settings.' : 'Your account and password.' }}</p>
        </header>

        @if (session('success'))
            <p role="status" class="text-sm font-medium text-emerald-800">{{ session('success') }}</p>
        @endif

        @if ($role === 'shop_admin')
            <x-tenant-storage-summary :tier="$subscriptionTier" :usage="$storageUsage" :extra-gigabytes="$extraGigabytes" />
        @endif

        <section class="rounded-xl border border-slate-200 bg-white p-5 sm:p-7" aria-labelledby="profile-information-heading">
            @if ($role === 'shop_admin')
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            @else
                <h2 id="profile-information-heading" class="text-lg font-semibold text-slate-950">Account information</h2>
                <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="font-medium text-slate-600">Name</dt><dd class="mt-1 break-words text-slate-950">{{ $user->name }}</dd></div>
                    <div><dt class="font-medium text-slate-600">Username</dt><dd class="mt-1 break-all text-slate-950">{{ $user->username ?: 'Not assigned' }}</dd></div>
                    <div><dt class="font-medium text-slate-600">Contact email</dt><dd class="mt-1 break-all text-slate-950">{{ $user->email ?: 'Not provided' }}</dd></div>
                    <div><dt class="font-medium text-slate-600">Role</dt><dd class="mt-1 text-slate-950">{{ ucwords(str_replace('_', ' ', $role)) }}</dd></div>
                </dl>
            @endif
        </section>

        <section id="account-password" class="scroll-mt-20 rounded-xl border border-slate-200 bg-white p-5 sm:p-7" aria-labelledby="settings-password-heading">
            <div class="max-w-xl">
                <h2 id="settings-password-heading" class="text-lg font-semibold text-slate-950">Change password</h2>
                @include('app.settings.partials.password')
            </div>
        </section>

        @if ($role === 'shop_admin')
            <details id="inventory-configuration" class="rounded-xl border border-slate-200 bg-white p-5 sm:p-7"
                     @if ($errors->hasAny(['stock_age_days', 'expiry_warning_days', 'stock_movement_threshold'])) open @endif>
                <summary class="w-fit cursor-pointer text-lg font-semibold text-slate-950 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-teal-700">Inventory configuration</summary>
                <div class="mt-5 space-y-6">
                    <section id="stock-review-settings" class="scroll-mt-20" aria-labelledby="stock-review-title">
                        <h2 id="stock-review-title" class="text-lg font-semibold text-slate-950">Stock age and expiry</h2>
                        <p class="mt-2 text-sm text-slate-600">These windows apply to the remaining units of each delivery in this shop.</p>
                        <form action="{{ route('app.settings.stock-review.update') }}" method="POST" class="mt-4 space-y-3">
                            @csrf
                            @method('PUT')
                            <div class="grid gap-3 sm:grid-cols-2">
                                <x-input type="number" name="stock_age_days" label="Review stock after this many days on hand" min="1" max="3650" step="1" :value="$stockReview->ageDays" required />
                                <x-input type="number" name="expiry_warning_days" label="Warn this many days before expiry" min="0" max="3650" step="1" :value="$stockReview->warningDays" required />
                            </div>
                            <button type="submit" class="btn-primary">Save review windows</button>
                        </form>
                    </section>
                    <section id="stock-movement-settings" class="scroll-mt-20 border-t border-slate-200 pt-6" aria-labelledby="stock-movement-heading">
                        <h2 id="stock-movement-heading" class="text-lg font-semibold text-slate-950">Stock movement</h2>
                        <p id="threshold-help" class="mt-2 text-sm text-slate-600">Products are fast moving when they reach this number of units sold in the last 30 days. Products with fewer sales are slow moving; no recorded sales are shown separately.</p>
                        <form method="POST" action="{{ route('app.settings.stock-movement.update') }}" class="mt-4 max-w-sm space-y-3">
                            @csrf
                            @method('PUT')
                            <label for="stock-movement-threshold" class="form-label">Fast-moving threshold (units sold)</label>
                            <input id="stock-movement-threshold" name="stock_movement_threshold" type="number" min="2" max="1000000" step="1" required value="{{ old('stock_movement_threshold', $movementThreshold) }}" aria-describedby="threshold-help{{ $errors->has('stock_movement_threshold') ? ' threshold-error' : '' }}" @if ($errors->has('stock_movement_threshold')) aria-invalid="true" @endif class="form-control w-full">
                            @error('stock_movement_threshold')<p id="threshold-error" class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                            <button type="submit" class="btn-primary">Save stock movement setting</button>
                        </form>
                    </section>
                </div>
            </details>

            <details class="rounded-xl border border-slate-200 bg-white p-5 sm:p-7" @if ($errors->has('theme')) open @endif>
                <summary class="w-fit cursor-pointer text-lg font-semibold text-slate-950 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-teal-700">Workspace appearance</summary>
                <div class="mt-5">
                    @include('app.settings.partials.appearance')
                </div>
            </details>
        @endif
    </div>
</x-layouts.app>
