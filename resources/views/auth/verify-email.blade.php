<x-guest-layout>
    <x-slot name="title">Verify email</x-slot>

    <header class="mb-6">
        <p class="text-app-label text-primary">Email verification</p>
        <h1 class="mt-2 text-app-headline text-ink">Check your email</h1>
        <p class="mt-2 max-w-copy text-app-body-sm text-ink-muted">
            Open the verification link we sent to your email address before continuing to your workspace.
        </p>
    </header>

    @if (session('status') == 'verification-link-sent')
        <div class="alert alert-success mb-5" role="status">
            A new verification link has been sent to your email address.
        </div>
    @endif

    <div class="flex flex-col gap-3 sm:flex-row">
        <form method="POST" action="{{ route('verification.send') }}" class="sm:flex-1">
            @csrf

            <x-primary-button class="w-full">
                Resend verification email
            </x-primary-button>
        </form>

        <form method="POST" action="{{ route('logout') }}" class="sm:flex-1">
            @csrf

            <button type="submit" class="btn-secondary w-full">
                Log out
            </button>
        </form>
    </div>
</x-guest-layout>
