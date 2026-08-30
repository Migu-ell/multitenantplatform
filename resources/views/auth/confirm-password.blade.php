<x-guest-layout>
    <x-slot name="title">Confirm password</x-slot>

    <header class="mb-6">
        <p class="text-app-label text-primary">Security check</p>
        <h1 class="mt-2 text-app-headline text-ink">Confirm it is you</h1>
        <p class="mt-2 max-w-copy text-app-body-sm text-ink-muted">
            Enter your current password to continue to this protected area.
        </p>
    </header>

    <x-form-errors title="We could not confirm your password." />

    <form method="POST" action="{{ route('password.confirm') }}">
        @csrf

        <div>
            <x-input-label for="password" value="Current password" :required="true" />

            <x-text-input
                id="password"
                class="mt-2 block w-full"
                type="password"
                name="password"
                required
                autofocus
                autocomplete="current-password"
            />

            <x-input-error :messages="$errors->get('password')" for="password" class="mt-2" />
        </div>

        <x-primary-button class="mt-5 w-full">
            Confirm password
        </x-primary-button>
    </form>
</x-guest-layout>
