<x-guest-layout :offline-owner-key="$offlineOwnerKey" :show-error-summary="false">
    <h1 class="text-2xl font-semibold text-slate-950">{{ auth()->user()->password_change_required ? 'Choose your personal password' : 'Change password' }}</h1>
    <p class="mt-2 text-sm leading-6 text-slate-600">
        @if (auth()->user()->password_change_required)
            Your shop administrator set a temporary password. Choose a personal password before continuing.
        @else
            Confirm your current password, then choose a new one. You will sign in again after saving.
        @endif
    </p>
    @include('profile.partials.staff-password-form', ['autofocusCurrentPassword' => true])
    <p class="mt-5 text-sm text-slate-600">Forgot your current password? Ask your shop administrator to reset it.</p>
    @unless (auth()->user()->password_change_required)
        <a href="{{ route('profile.edit') }}" class="mt-3 inline-flex min-h-11 items-center text-sm font-semibold text-teal-700 underline underline-offset-4">Back to my profile</a>
    @endunless
    <form method="POST" action="{{ route('logout') }}" class="mt-3" data-offline-logout>
        @csrf
        <button type="submit" class="inline-flex min-h-11 items-center text-sm font-semibold text-slate-700 underline underline-offset-4">Sign out</button>
    </form>
</x-guest-layout>
