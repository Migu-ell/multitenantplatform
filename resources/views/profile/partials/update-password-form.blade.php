<section>
    <header>
        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">Change password</h2>
        @if (auth()->user()?->role === 'shop_admin')
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Confirm your current password, then enter the six-digit code sent to your registered email before setting a new password.</p>
        @else
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Change your password using your current password. If you forgot it, ask your shop administrator to reset it.</p>
        @endif
    </header>

    @if (auth()->user()?->role === 'shop_admin')
        <a href="{{ route('password.change') }}" class="btn-primary mt-5">Change password</a>
    @else
        @include('profile.partials.staff-password-form')
    @endif
</section>
