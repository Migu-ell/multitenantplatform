<x-guest-layout>
    <div class="mb-6">
        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-emerald-700">Account Recovery</p>
        <h1 class="mt-2 text-2xl font-semibold tracking-tight text-slate-950">Reset your password</h1>
        <p class="mt-2 text-sm leading-6 text-slate-600">Enter your account email and we will send a secure link so you can create a new password.</p>
    </div>

    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ route('password.email') }}" class="space-y-5">
        @csrf

        <div>
            <x-input-label for="email" :value="__('Email address')" />
            <x-text-input id="email" class="mt-2 block w-full" type="email" name="email" :value="old('email')" required autofocus placeholder="you@example.com" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <x-primary-button class="w-full">
            Send reset link
        </x-primary-button>

        <div class="text-center">
            <a href="{{ url('/login') }}" class="text-sm font-semibold text-slate-700 transition hover:text-slate-950">Back to login</a>
        </div>
    </form>
</x-guest-layout>
