<x-guest-layout>
    <x-slot name="title">Reset password</x-slot>

    <header class="mb-6">
        <p class="text-app-label text-primary">Account recovery</p>
        <h1 class="mt-2 text-app-headline text-ink">Choose a new password</h1>
        <p class="mt-2 max-w-copy text-app-body-sm text-ink-muted">
            Create a password with at least 8 characters for your MAGJP account.
        </p>
    </header>

    <x-form-errors title="We could not reset your password." />

    <form method="POST" action="{{ route('password.store') }}">
        @csrf

        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        <x-input
            id="email"
            type="email"
            name="email"
            label="Email address"
            :value="old('email', $request->email)"
            autocomplete="username"
            required
            autofocus
        />

        <x-input
            id="password"
            type="password"
            name="password"
            label="New password"
            helper="Use at least 8 characters."
            autocomplete="new-password"
            required
        />

        <x-input
            id="password_confirmation"
            type="password"
            name="password_confirmation"
            label="Confirm new password"
            autocomplete="new-password"
            required
        />

        <x-primary-button class="w-full">
            Reset password
        </x-primary-button>
    </form>
</x-guest-layout>
