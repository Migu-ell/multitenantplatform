<form method="POST" action="{{ route('staff.password.update') }}" class="mt-6 space-y-5">
    @csrf
    @method('PUT')
    <div>
        <x-input-label for="current_password" value="Current password" />
        <x-text-input id="current_password" name="current_password" type="password" class="mt-2 block w-full" autocomplete="current-password" required :autofocus="$autofocusCurrentPassword ?? false" />
        <x-input-error :messages="$errors->get('current_password')" class="mt-2" />
    </div>
    <div>
        <x-input-label for="password" value="New password" />
        <x-text-input id="password" name="password" type="password" class="mt-2 block w-full" autocomplete="new-password" minlength="12" maxlength="72" aria-describedby="staff-password-help" required />
        <p id="staff-password-help" class="mt-2 text-sm text-slate-600">Use at least 12 characters and a different password from your current one.</p>
        <x-input-error :messages="$errors->get('password')" class="mt-2" />
    </div>
    <div>
        <x-input-label for="password_confirmation" value="Confirm new password" />
        <x-text-input id="password_confirmation" name="password_confirmation" type="password" class="mt-2 block w-full" autocomplete="new-password" minlength="12" maxlength="72" required />
    </div>
    <p class="text-sm text-slate-600">You will sign in again after saving your new password.</p>
    <x-primary-button>Save new password</x-primary-button>
</form>
