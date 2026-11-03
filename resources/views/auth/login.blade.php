<x-guest-layout :show-error-summary="false">
    <div class="mb-6">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-950">Welcome back</h1>
        <p class="mt-2 text-sm leading-6 text-slate-600">{{ request()->routeIs('admin.*') ? 'Use your platform administrator account.' : 'Shop administrators use email. Staff use the username provided by their shop administrator.' }}</p>
    </div>

    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ request()->routeIs('admin.*') ? route('admin.login') : url('/login') }}" class="space-y-5" data-required-cues="false">
        @csrf

        <div>
            <x-input-label for="email" :value="request()->routeIs('admin.*') ? 'Email address' : 'Email or staff username'" />
            <x-text-input id="email" class="mt-2 block w-full" type="text" name="email" :value="old('email')" required autofocus autocomplete="username" :placeholder="request()->routeIs('admin.*') ? 'you@example.com' : 'Email or username'" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" aria-live="polite" />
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
            <x-input-error :messages="$errors->get('password')" class="mt-2" aria-live="polite" />
        </div>

        <label for="remember_me" class="flex items-center gap-2 text-sm font-medium text-slate-700">
            <input id="remember_me" type="checkbox" class="rounded border-slate-300 text-emerald-600 shadow-sm focus:ring-emerald-500" name="remember" value="1" @checked(old('remember')) aria-describedby="remember-help">
            Remember me for 30 days
        </label>
        <p id="remember-help" class="text-xs leading-5 text-slate-600">Use this on a trusted device. Offline checkout permissions are separate.</p>

        <x-primary-button class="w-full">
            Log in
        </x-primary-button>
    </form>
</x-guest-layout>
