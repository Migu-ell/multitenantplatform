<x-guest-layout>
    <x-slot name="title">Forgot password</x-slot>

    <header class="mb-6">
        <p class="text-app-label text-primary">Account recovery</p>
        <h1 class="mt-2 text-app-headline text-ink">Reset your password</h1>
        <p class="mt-2 max-w-copy text-app-body-sm text-ink-muted">
            Enter the email address for your shop account. We will send you a secure password reset link.
        </p>
    </header>

    @if (session('status'))
        <div class="alert alert-success mb-5" role="status">
            {{ session('status') }}
        </div>
    @endif

    <x-form-errors title="We could not send the reset link." />

    <form method="POST" action="{{ route('password.email') }}">
        @csrf

        <x-input
            id="email"
            type="email"
            name="email"
            label="Email address"
            :value="old('email')"
            placeholder="you@example.com"
            autocomplete="email"
            required
            autofocus
        />

        <x-primary-button class="w-full">
            Email reset link
        </x-primary-button>

        <div class="mt-3 text-center">
            <a
                href="{{ route('login') }}"
                class="inline-flex min-h-control items-center justify-center rounded-control px-3 text-app-label text-ink-muted transition duration-state hover:bg-surface-subtle hover:text-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
            >
                Back to sign in
            </a>
        </div>
    </form>
</x-guest-layout>
