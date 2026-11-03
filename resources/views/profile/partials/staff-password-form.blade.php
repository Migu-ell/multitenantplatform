<div data-password-recovery>
<form method="POST" action="{{ route('staff.password.update') }}" class="mt-6 space-y-5" data-password-recovery-reset>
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
        <p id="staff-password-help" data-password-length-status data-met="false" class="mt-2 flex items-center gap-1.5 text-xs leading-5 text-slate-600">
            <x-lucide name="x" class="h-4 w-4 shrink-0" data-password-length-cross />
            <x-lucide name="check" class="h-4 w-4 shrink-0" data-password-length-check hidden />
            <span>At least 12 characters</span>
            <span class="sr-only" data-password-length-feedback aria-live="polite">Minimum length not met.</span>
        </p>
        <p class="mt-1 text-sm text-slate-600">Choose a different password from your current one.</p>
        <x-input-error :messages="$errors->get('password')" class="mt-2" />
    </div>
    <div>
        <x-input-label for="password_confirmation" value="Confirm new password" />
        <x-text-input id="password_confirmation" name="password_confirmation" type="password" class="mt-2 block w-full" autocomplete="new-password" minlength="12" maxlength="72" aria-describedby="staff-password-confirmation-feedback" required />
        <p id="staff-password-confirmation-feedback" data-password-confirmation-error hidden aria-live="polite" class="mt-2 text-sm text-red-700"></p>
        <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" data-password-confirmation-server-error />
    </div>
    <p class="text-sm text-slate-600">You will sign in again after saving your new password.</p>
    <x-primary-button>Save new password</x-primary-button>
</form>
</div>
