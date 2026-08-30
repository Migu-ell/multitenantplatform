<x-guest-layout>
    @php
        $centralDomains = config('tenancy.central_domains', []);
        $isCentral = in_array(request()->getHost(), $centralDomains, true);
        $loginRoute = $isCentral ? 'admin.login' : 'login';
    @endphp

    <header class="mb-6">
        <p class="text-app-label text-primary">MAGJP account</p>
        <h1 class="mt-2 text-app-headline text-ink">Create your account</h1>
        <p class="mt-2 max-w-copy text-app-body-sm text-ink-muted">
            Set up your sign-in details for this workspace.
        </p>
    </header>

    <x-form-errors title="We could not create your account." />

    <form method="POST" action="{{ route('register') }}">
        @csrf

        <x-input
            id="name"
            type="text"
            name="name"
            label="Name"
            :value="old('name')"
            autocomplete="name"
            required
            autofocus
        />

        <x-input
            id="email"
            type="email"
            name="email"
            label="Email address"
            :value="old('email')"
            placeholder="you@example.com"
            autocomplete="email"
            required
        />

        <x-input
            id="password"
            type="password"
            name="password"
            label="Password"
            helper="Use at least 8 characters."
            autocomplete="new-password"
            required
        />

        <x-input
            id="password_confirmation"
            type="password"
            name="password_confirmation"
            label="Confirm password"
            autocomplete="new-password"
            required
        />

        <x-primary-button class="w-full">
            Create account
        </x-primary-button>

        <div class="mt-3 text-center">
            <a
                class="inline-flex min-h-control items-center justify-center rounded-control px-3 text-app-label text-ink-muted transition duration-state hover:bg-surface-subtle hover:text-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                href="{{ route($loginRoute) }}"
            >
                Already have an account? Sign in
            </a>
        </div>
    </form>
</x-guest-layout>
