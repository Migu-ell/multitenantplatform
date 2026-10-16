<section>
    <header>
        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">Change password</h2>
        @if (auth()->user()?->role === 'shop_admin')
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Confirm your current password, then enter the six-digit code sent to your registered email before setting a new password.</p>
        @else
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Ask your shop administrator to reset your password. The verification code is sent to the administrator's email.</p>
        @endif
    </header>

    @if (auth()->user()?->role === 'shop_admin')
        <a href="{{ route('password.change') }}" class="mt-5 inline-flex items-center justify-center rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600">Change password</a>
    @endif
</section>
