<x-guest-layout :show-error-summary="false">
    @php
        $resendAvailableAt = (int) ($resendAvailableAt ?? 0);
        $resendRemaining = max(0, $resendAvailableAt - now()->timestamp);
    @endphp
    <div data-password-recovery data-resend-available-at="{{ $resendAvailableAt }}" data-server-now="{{ now()->timestamp }}">
    <div class="mb-6">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-950">Check your email</h1>
        <p class="mt-2 text-sm leading-6 text-slate-600">Enter the six-digit code sent to your shop administrator email, then choose a new password.</p>
    </div>

    @if (session('status'))
        <p role="status" class="mb-4 text-sm leading-6 text-emerald-800">{{ session('status') }}</p>
    @endif

    <form method="POST" action="{{ route('password.store') }}" class="space-y-5" data-password-recovery-reset>
        @csrf

        <input type="hidden" name="challenge_id" value="{{ $challengeId }}">

        <div>
            <div class="flex items-center justify-between gap-3">
                <x-input-label for="email" :value="__('Email address')" />
                <a href="{{ route('password.request') }}" class="inline-flex min-h-11 items-center rounded text-sm font-semibold text-teal-700 underline-offset-4 hover:text-teal-900 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">Change email</a>
            </div>
            <x-text-input id="email" class="mt-2 block w-full" type="email" name="email" :value="$email" readonly autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
            <x-input-error :messages="$errors->get('challenge_id')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="code" value="Six-digit email code" />
            <x-text-input id="code" class="mt-2 block w-full tracking-[0.2em] tabular-nums" type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus aria-describedby="code-help" />
            <p id="code-help" class="mt-2 text-xs leading-5 text-slate-600">Use the most recent code. It expires in 10 minutes.</p>
            <x-input-error :messages="$errors->get('code')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="password" :value="__('New password')" />
            <x-text-input id="password" class="mt-2 block w-full" type="password" name="password" minlength="12" maxlength="72" required autocomplete="new-password" aria-describedby="password-help" />
            <p id="password-help" data-password-length-status data-met="false" class="mt-2 flex items-center gap-1.5 text-xs leading-5 text-slate-600">
                <x-lucide name="x" class="h-4 w-4 shrink-0" data-password-length-cross />
                <x-lucide name="check" class="h-4 w-4 shrink-0" data-password-length-check hidden />
                <span>At least 12 characters</span>
                <span class="sr-only" data-password-length-feedback aria-live="polite">Minimum length not met.</span>
            </p>
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="password_confirmation" :value="__('Confirm password')" />
            <x-text-input id="password_confirmation" class="mt-2 block w-full" type="password" name="password_confirmation" minlength="12" maxlength="72" required autocomplete="new-password" aria-describedby="password-confirmation-feedback" />
            <p id="password-confirmation-feedback" data-password-confirmation-error hidden aria-live="polite" class="mt-2 text-sm text-red-700"></p>
            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" data-password-confirmation-server-error />
        </div>

        <x-primary-button class="w-full">
            Reset password
        </x-primary-button>
    </form>

    <form method="POST" action="{{ route('password.email') }}" class="mt-5 border-t border-slate-200 pt-5" data-password-recovery-resend>
        @csrf
        <input type="hidden" name="email" value="{{ $email }}">
        <p class="text-sm text-slate-600">Didn't receive a code?</p>
        <p id="resend-status" data-resend-status role="timer" aria-live="off" class="mt-1 text-sm tabular-nums text-slate-600">
            @if ($resendRemaining > 0)
                You can request another code in {{ sprintf('%02d:%02d', intdiv($resendRemaining, 60), $resendRemaining % 60) }}.
            @else
                You can request another code now.
            @endif
        </p>
        <p data-resend-announcement role="status" aria-live="polite" class="sr-only"></p>
        <button type="submit" data-resend-code @disabled($resendRemaining > 0) aria-describedby="resend-status" class="mt-3 inline-flex min-h-11 items-center justify-center rounded-lg border border-teal-700 px-4 py-2 text-sm font-semibold text-teal-700 transition hover:bg-teal-50 hover:text-teal-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700 disabled:cursor-not-allowed disabled:border-slate-200 disabled:bg-slate-100 disabled:text-slate-600">Send another code</button>
        <noscript><p class="mt-2 text-xs leading-5 text-slate-600">Reload this page after waiting to check when another code can be requested.</p></noscript>
    </form>
    </div>
</x-guest-layout>
