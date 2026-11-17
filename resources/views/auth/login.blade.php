@php($renewal = $renewal ?? false)
@php($termsRequired = $termsRequired ?? false)
<x-guest-layout :show-error-summary="false" :offline-owner-key="$offlineDeviceOwnerKey ?? null">
    <div class="mb-6">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-950">{{ $renewal ? 'Review updated terms' : 'Welcome back' }}</h1>
        <p class="mt-2 text-sm leading-6 text-slate-600">{{ $renewal ? 'Your session is still active. Review and agree to the current terms to continue.' : (request()->routeIs('admin.*') ? 'Use your platform administrator account.' : 'Shop administrators use email. Staff use the username provided by their shop administrator.') }}</p>
    </div>

    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ $renewal ? route('tenant.legal.accept.store') : (request()->routeIs('admin.*') ? route('admin.login') : url('/login')) }}" class="space-y-5" data-required-cues="false"
          x-data="tenantLogin({ enabled: @js(! $renewal && $termsRequired), promptVisible: @js($renewal || $errors->has('terms_accepted') || $errors->has('terms_version')), termsVersion: @js($terms['version'] ?? '') })"
          @submit="submit($event)">
        @csrf
        <div x-cloak x-show="errors.length" x-ref="loginErrors" tabindex="-1" role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            <ul class="list-inside list-disc"><template x-for="(message, index) in errors" :key="index"><li x-text="message"></li></template></ul>
        </div>

        @unless ($renewal)
        <div>
            <x-input-label for="email" :value="request()->routeIs('admin.*') ? 'Email address' : 'Email or staff username'" />
            <x-text-input id="email" class="mt-2 block w-full" type="text" name="email" :value="old('email')" required autofocus autocomplete="username" :placeholder="request()->routeIs('admin.*') ? 'you@example.com' : 'Email or username'" x-bind:readonly="submitting" @input="accountChanged()" @change="accountChanged()" />
            <div x-show="!submitted"><x-input-error :messages="$errors->get('email')" class="mt-2" aria-live="polite" /></div>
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
            <x-text-input id="password" class="mt-2 block w-full" type="password" name="password" required autocomplete="current-password" placeholder="Enter your password" x-bind:readonly="submitting" />
            <div x-show="!submitted"><x-input-error :messages="$errors->get('password')" class="mt-2" aria-live="polite" /></div>
        </div>

        <label for="remember_me" class="flex items-center gap-2 text-sm font-medium text-slate-700">
            <input id="remember_me" type="checkbox" class="rounded border-slate-300 text-emerald-600 shadow-sm focus:ring-emerald-500" name="remember" value="1" @checked(old('remember'))>
            Remember me for 30 days
        </label>
        @endunless

        @if ($termsRequired)
            @include('legal.partials.login-agreement')
        @endif

        <x-primary-button class="w-full" x-bind:disabled="submitting || {{ $renewal && $termsRequired ? '!termsAgreed' : 'false' }}" x-bind:aria-busy="submitting">
            <span x-cloak x-show="submitting">Logging in…</span>
            <span x-show="!submitting">
            {{ $renewal ? 'Continue to workspace' : 'Log in' }}
            </span>
        </x-primary-button>
    </form>
    @if ($renewal)
        <form method="POST" action="{{ route('logout') }}" class="mt-4" data-offline-logout>
            @csrf
            <button type="submit" class="min-h-11 text-sm font-semibold text-slate-700 underline underline-offset-4">Sign out instead</button>
        </form>
    @endif
</x-guest-layout>
