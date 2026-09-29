<x-guest-layout>
    <div class="mb-6">
        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-emerald-700">Secure Login</p>
        <h1 class="mt-2 text-2xl font-semibold tracking-tight text-slate-950">Welcome back</h1>
        <p class="mt-2 text-sm leading-6 text-slate-600">Sign in with your assigned account to continue to your workspace.</p>
    </div>

    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ request()->routeIs('admin.*') ? route('admin.login') : url('/login') }}" class="space-y-5">
        @csrf

        <div>
            <x-input-label for="email" :value="__('Email address')" />
            <x-text-input id="email" class="mt-2 block w-full" type="email" name="email" :value="old('email')" required autofocus autocomplete="username" placeholder="you@example.com" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div>
            <div class="flex items-center justify-between gap-3">
                <x-input-label for="password" :value="__('Password')" />
                @if (! request()->routeIs('admin.*') && Route::has('password.request'))
                    <a class="text-sm font-semibold text-emerald-700 transition hover:text-emerald-800 focus:outline-none focus:ring-4 focus:ring-emerald-500/10" href="{{ route('password.request') }}">
                        Forgot password?
                    </a>
                @endif
            </div>
            <x-text-input id="password" class="mt-2 block w-full" type="password" name="password" required autocomplete="current-password" placeholder="Enter your password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <label for="remember_me" class="flex items-center gap-2 text-sm font-medium text-slate-700">
            <input id="remember_me" type="checkbox" class="rounded border-slate-300 text-emerald-600 shadow-sm focus:ring-emerald-500" name="remember">
            Remember me
        </label>

        <x-primary-button class="w-full">
            Log in
        </x-primary-button>
    </form>
</x-guest-layout>
