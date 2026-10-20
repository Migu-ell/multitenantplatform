<x-layouts.super-admin title="Change administrator password">
    <div class="mx-auto max-w-7xl space-y-6">
        <header>
            <a href="{{ route('admin.settings.index') }}" class="inline-flex min-h-11 items-center gap-2 text-sm font-semibold text-teal-700"><i class="fas fa-arrow-left" aria-hidden="true"></i> Settings</a>
            <h1 class="mt-2 text-2xl font-semibold text-slate-950">Change administrator password</h1>
            <p id="admin-password-help" class="mt-2 text-sm text-slate-600">Use at least 12 characters. You will sign in again after changing your password.</p>
        </header>
        <form method="POST" action="{{ route('admin.settings.password.update') }}" class="max-w-xl space-y-5 rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
            @csrf
            @method('PUT')
            <div>
                <x-input-label for="admin-current-password" value="Current password" />
                <x-text-input id="admin-current-password" name="current_password" type="password" autocomplete="current-password" required class="mt-2 block min-h-11 w-full" :aria-invalid="$errors->has('current_password') ? 'true' : 'false'" />
                <x-input-error :messages="$errors->get('current_password')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="admin-new-password" value="New password" />
                <x-text-input id="admin-new-password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required class="mt-2 block min-h-11 w-full" aria-describedby="admin-password-help" :aria-invalid="$errors->has('password') ? 'true' : 'false'" />
                <x-input-error :messages="$errors->get('password')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="admin-confirm-password" value="Confirm new password" />
                <x-text-input id="admin-confirm-password" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="72" required class="mt-2 block min-h-11 w-full" />
            </div>
            <div class="flex flex-wrap justify-end gap-3 border-t border-slate-200 pt-5">
                <a href="{{ route('admin.settings.index') }}" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary">Change password</button>
            </div>
        </form>
    </div>
</x-layouts.super-admin>
