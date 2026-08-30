@php
    $isCentralLogin = request()->routeIs('admin.*');
    $tenantName = ! $isCentralLogin && function_exists('tenancy') && tenancy()->initialized
        ? trim((string) tenant('shop_name'))
        : '';
    $workspaceName = $isCentralLogin
        ? 'platform administration'
        : ($tenantName !== '' ? $tenantName : 'this shop workspace');
@endphp

<x-guest-layout>
    <x-slot name="title">Sign in</x-slot>

    <header>
        <p class="auth-access-label">
            {{ $isCentralLogin ? 'Platform administration' : 'Shop workspace access' }}
        </p>
        <h1 class="auth-login-title">
            Sign in to {{ $workspaceName }}
        </h1>
        <p class="auth-login-copy">
            {{ $isCentralLogin
                ? 'Use your superadmin account to provision tenant workspaces and review central platform operations.'
                : 'Use the account assigned by your shop administrator. Your role determines which records and actions are available.' }}
        </p>
    </header>

    @if (session('status'))
        <div class="alert alert-success mt-5" role="status">
            {{ session('status') }}
        </div>
    @endif

    <x-form-errors title="We could not sign you in." class="mt-5" />

    <form
        method="POST"
        action="{{ $isCentralLogin ? route('admin.login') : url('/login') }}"
        class="auth-login-form"
    >
        @csrf

        <div class="auth-login-fields">
            <x-input
                id="email"
                type="email"
                name="email"
                label="Email address"
                :value="old('email')"
                placeholder="you@example.com"
                autocomplete="username"
                required
                autofocus
            />

            <div class="mb-4">
                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                    <x-input-label for="password" value="Password" :required="true" />

                    @if (! $isCentralLogin && Route::has('password.request'))
                        <a
                            href="{{ route('password.request') }}"
                            class="inline-flex min-h-control items-center rounded-control text-app-label text-primary transition duration-state hover:text-primary-hover focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                        >
                            Forgot password?
                        </a>
                    @endif
                </div>

                <x-text-input
                    id="password"
                    class="mt-2 block w-full"
                    type="password"
                    name="password"
                    required
                    autocomplete="current-password"
                    placeholder="Enter your password"
                />
                <x-input-error :messages="$errors->get('password')" for="password" class="mt-2" />
            </div>
        </div>

        <div class="auth-login-actions">
            <label for="remember_me" class="auth-remember-label">
                <input
                    id="remember_me"
                    type="checkbox"
                    class="h-5 w-5 rounded-control border-control-boundary text-primary focus:ring-focus"
                    name="remember"
                >
                <span>Keep me signed in on this device</span>
            </label>

            <x-primary-button class="auth-submit">
                Sign in
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
