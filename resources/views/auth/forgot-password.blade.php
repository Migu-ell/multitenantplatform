<x-guest-layout :show-error-summary="false">
    <div class="mb-6">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-950">Reset your password</h1>
        <p class="mt-2 text-sm leading-6 text-slate-600">Enter your shop administrator email. We will send a six-digit code to verify the reset request.</p>
        <p class="mt-2 text-sm leading-6 text-slate-600">Staff members: ask your shop administrator to reset your password.</p>
    </div>

    @if (session('status'))
        <p role="status" class="mb-4 text-sm leading-6 text-emerald-800">{{ session('status') }}</p>
    @endif

    <form method="POST" action="{{ route('password.email') }}" class="space-y-5">
        @csrf

        <div>
            <x-input-label for="email" :value="__('Email address')" />
            <x-text-input id="email" class="mt-2 block w-full" type="email" name="email" :value="old('email', $email ?? session('password_recovery_email', ''))" required autofocus autocomplete="username" placeholder="you@example.com" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" aria-live="polite" />
        </div>

        <x-primary-button class="w-full">
            Send email code
        </x-primary-button>

        <div class="text-center">
            <a href="{{ url('/login') }}" class="text-sm font-semibold text-slate-700 transition hover:text-slate-950">Back to login</a>
        </div>
    </form>
</x-guest-layout>
