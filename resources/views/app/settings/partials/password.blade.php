@if ($user->role !== 'shop_admin')
    <p class="mt-2 text-sm leading-6 text-slate-600">Use your current password. If you forgot it, ask your shop administrator to reset it.</p>
    @include('profile.partials.staff-password-form')
@else
    <p class="mt-2 text-sm leading-6 text-slate-600">Confirm your current password with a code sent to your registered email, then choose a new password here.</p>
    <x-auth-session-status class="mt-4" :status="session('status') && ! in_array(session('status'), ['profile-updated', 'email-code-sent', 'verification-link-sent'], true) ? session('status') : null" />
    <x-input-error :messages="old('email') || old('new_email') ? [] : $errors->get('code')" class="mt-2" />

    @if ($challengeId)
        <div data-password-recovery>
            <form method="POST" action="{{ route('password.update') }}" class="mt-5 space-y-5" data-password-recovery-reset>
                @csrf
                @method('PUT')
                <input type="hidden" name="challenge_id" value="{{ $challengeId }}">
                <div>
                    <x-input-label for="code" value="Six-digit email code" />
                    <x-text-input id="code" class="mt-2 block w-full tracking-[0.2em] tabular-nums" type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus aria-describedby="change-code-help" />
                    <p id="change-code-help" class="mt-2 text-xs leading-5 text-slate-600">Use the most recent code sent to {{ $recipientEmail }}.</p>
                    <x-input-error :messages="old('email') || old('new_email') ? [] : $errors->get('challenge_id')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="password" value="New password" />
                    <x-text-input id="password" class="mt-2 block w-full" type="password" name="password" minlength="12" maxlength="72" required autocomplete="new-password" aria-describedby="change-password-help" />
                    <p id="change-password-help" data-password-length-status data-met="false" class="mt-2 flex items-center gap-1.5 text-xs leading-5 text-slate-600">
                        <x-lucide name="x" class="h-4 w-4 shrink-0" data-password-length-cross />
                        <x-lucide name="check" class="h-4 w-4 shrink-0" data-password-length-check hidden />
                        <span>At least 12 characters</span>
                        <span class="sr-only" data-password-length-feedback aria-live="polite">Minimum length not met.</span>
                    </p>
                    <x-input-error :messages="$errors->get('password')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="password_confirmation" value="Confirm new password" />
                    <x-text-input id="password_confirmation" class="mt-2 block w-full" type="password" name="password_confirmation" minlength="12" maxlength="72" required autocomplete="new-password" aria-describedby="change-password-confirmation-feedback" />
                    <p id="change-password-confirmation-feedback" data-password-confirmation-error hidden aria-live="polite" class="mt-2 text-sm text-red-700"></p>
                    <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" data-password-confirmation-server-error />
                </div>
                <x-primary-button>Save new password</x-primary-button>
            </form>
        </div>
        <details id="password-resend" class="mt-5 border-t border-slate-200 pt-4" @if ($errors->has('current_password')) open @endif>
            <summary class="w-fit cursor-pointer text-sm font-semibold text-teal-700">Need another code?</summary>
            <form method="POST" action="{{ route('password.code') }}" class="mt-4 space-y-4">
                @csrf
                <p class="text-sm text-slate-600">Re-enter your current password. Wait at least a minute between code requests.</p>
                <x-input-label for="resend_current_password" value="Current password" />
                <x-text-input id="resend_current_password" class="block w-full" type="password" name="current_password" required autocomplete="current-password" />
                <x-input-error :messages="$errors->get('current_password')" />
                <x-primary-button>Send another code</x-primary-button>
            </form>
        </details>
    @else
        <form method="POST" action="{{ route('password.code') }}" class="mt-5 space-y-5">
            @csrf
            <div>
                <x-input-label for="current_password" value="Current password" />
                <x-text-input id="current_password" class="mt-2 block w-full" type="password" name="current_password" required autocomplete="current-password" />
                <x-input-error :messages="$errors->get('current_password')" class="mt-2" />
            </div>
            <x-primary-button>Send email code</x-primary-button>
        </form>
    @endif
@endif
