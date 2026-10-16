<x-guest-layout>
    <div class="mb-6">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-950">Check your email</h1>
        <p class="mt-2 text-sm leading-6 text-slate-600">Enter the six-digit code sent to your shop administrator email, then choose a new password.</p>
    </div>

    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ route('password.store') }}" class="space-y-5">
        @csrf

        <input type="hidden" name="challenge_id" value="{{ $challengeId }}">

        <div>
            <x-input-label for="email" :value="__('Email address')" />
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
            <x-text-input id="password" class="mt-2 block w-full" type="password" name="password" minlength="12" required autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="password_confirmation" :value="__('Confirm password')" />
            <x-text-input id="password_confirmation" class="mt-2 block w-full" type="password" name="password_confirmation" minlength="12" required autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <x-primary-button class="w-full">
            Reset password
        </x-primary-button>
    </form>

    <form method="POST" action="{{ route('password.email') }}" class="mt-5 border-t border-slate-200 pt-5">
        @csrf
        <input type="hidden" name="email" value="{{ $email }}">
        <p class="text-sm text-slate-600">Didn't receive a code? You can request another after a minute.</p>
        <button type="submit" class="mt-2 text-sm font-semibold text-emerald-700 underline-offset-4 hover:text-emerald-800 hover:underline focus-visible:rounded focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600">Send another code</button>
    </form>
</x-guest-layout>
