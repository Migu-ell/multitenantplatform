<x-layouts.app>
    <div class="mx-auto max-w-2xl">
        <a href="{{ route('profile.edit') }}" class="mb-5 inline-flex items-center gap-2 text-sm font-semibold text-emerald-700 hover:text-emerald-800 focus-visible:rounded focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600">
            <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" /> Back to profile
        </a>

        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-950">Change your password</h1>
            <p class="mt-2 text-sm leading-6 text-slate-600">For your security, confirm this change with a six-digit code sent to your registered shop administrator email{{ $recipientEmail ? ': '.$recipientEmail : '' }}.</p>

            <x-auth-session-status class="mt-5" :status="session('status')" />
            <x-input-error :messages="$errors->get('code')" class="mt-2" />

            @if ($challengeId)
                <div data-password-recovery>
                <form method="POST" action="{{ route('password.update') }}" class="mt-6 space-y-5" data-password-recovery-reset>
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="challenge_id" value="{{ $challengeId }}">

                    <div>
                        <x-input-label for="code" value="Six-digit email code" />
                        <x-text-input id="code" class="mt-2 block w-full tracking-[0.2em] tabular-nums" type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus aria-describedby="change-code-help" />
                        <p id="change-code-help" class="mt-2 text-xs leading-5 text-slate-600">Enter the most recent code sent to your email.</p>
                        <x-input-error :messages="$errors->get('challenge_id')" class="mt-2" />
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

                <form method="POST" action="{{ route('password.code') }}" class="mt-6 border-t border-slate-200 pt-5">
                    @csrf
                    <p class="text-sm leading-6 text-slate-600">Need a new code? Re-enter your current password to request one. Please wait at least a minute between requests.</p>
                    <div class="mt-3">
                        <x-input-label for="resend_current_password" value="Current password" />
                        <x-text-input id="resend_current_password" class="mt-2 block w-full" type="password" name="current_password" required autocomplete="current-password" />
                        <x-input-error :messages="$errors->get('current_password')" class="mt-2" />
                    </div>
                    <button type="submit" class="mt-4 text-sm font-semibold text-emerald-700 underline-offset-4 hover:text-emerald-800 hover:underline focus-visible:rounded focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600">Send another code</button>
                </form>
            @else
                <form method="POST" action="{{ route('password.code') }}" class="mt-6 space-y-5">
                    @csrf
                    <div>
                        <x-input-label for="current_password" value="Current password" />
                        <x-text-input id="current_password" class="mt-2 block w-full" type="password" name="current_password" required autofocus autocomplete="current-password" />
                        <x-input-error :messages="$errors->get('current_password')" class="mt-2" />
                    </div>
                    <x-primary-button>Send email code</x-primary-button>
                </form>
            @endif
        </div>
    </div>
</x-layouts.app>
